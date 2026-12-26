(function (window, document) {
    'use strict';
    var desktop = window.nestposDesktop;
    if (!desktop || !desktop.localCore || desktop.localCore.version !== 1) return;

    var serial = 0;
    function id(prefix) {
        serial += 1;
        return String(prefix || 'pos') + '-' + Date.now().toString(36) + '-' + serial.toString(36);
    }
    function emit(result) {
        var state = result && result.state || 'rejected';
        document.documentElement.setAttribute('data-local-core-state', state);
        window.dispatchEvent(new CustomEvent('nestpos:local-core-state', { detail: result }));
        return result;
    }
    function timeoutFetch(url, options, timeout) {
        var controller = typeof AbortController === 'function' ? new AbortController() : null;
        var timer = setTimeout(function () { if (controller) controller.abort(); }, timeout || 8000);
        var opts = Object.assign({}, options || {});
        if (controller) opts.signal = controller.signal;
        return fetch(url, opts).finally(function () { clearTimeout(timer); });
    }
    function parse(response) {
        return response.json().catch(function () { return {}; }).then(function (body) {
            if (!response.ok || body.success === false || body.ok === false) throw Object.assign(new Error(body.message || 'Cloud request rejected'), {
                cloudRejected: response.status < 500, response: response, body: body
            });
            return Object.assign({ ok: true, success: true, state: 'cloud', local: false, redirect: response.url }, body);
        });
    }
    function command(type, aggregateId, payload, revision, commandId) {
        function invoke(expected) {
            return desktop.localCore.command({
                v: 1, id: commandId || id(type.replace(/\./g, '-')), type: type,
                aggregate_id: String(aggregateId), expected_revision: Number(expected || 0),
                payload: payload || {}
            }).then(emit);
        }
        if (revision !== undefined && revision !== null) return invoke(revision);
        return desktop.localCore.query({ v: 1, projection: 'revisions', id: String(aggregateId) })
            .then(function (answer) { return invoke(answer && answer.data || 0); });
    }
    function query(projection, projectionId) {
        return desktop.localCore.query({ v: 1, projection: projection, id: projectionId }).then(emit);
    }
    // Cloud remains authoritative whenever it is reachable. 4xx responses are
    // real business rejections and are never converted into local success.
    function cloudFirst(spec) {
        spec = spec || {};
        return timeoutFetch(spec.url, spec.options, spec.timeout).then(parse).then(emit).catch(function (error) {
            if (error && error.cloudRejected) return emit({
                ok: false, success: false, state: 'rejected', error: 'cloud_rejected',
                status: error.response.status, message: error.message
            });
            if (spec.external || !spec.command) return emit({
                ok: false, success: false, local: false, pending: false, state: 'rejected',
                error: 'external_call_not_queued', message: 'External submission needs internet and was not queued.'
            });
            return command(spec.command.type, spec.command.aggregate_id, spec.command.payload,
                spec.command.expected_revision, spec.command.id);
        });
    }
    function flow(type) {
        return function (aggregateId, payload, revision, cloud) {
            if (cloud && cloud.url) return cloudFirst(Object.assign({}, cloud, { command: {
                type: type, aggregate_id: aggregateId, payload: payload || {}, expected_revision: revision
            }}));
            return command(type, aggregateId, payload, revision);
        };
    }
    function reject(error, message, extra) {
        return emit(Object.assign({
            ok: false, success: false, local: true, pending: false,
            state: 'rejected', error: error, message: message
        }, extra || {}));
    }
    function normalizeHeldSaleSnapshot(orderId, input) {
        function invalid(message) { var error = new Error(message); error.code = 'invalid_sale_snapshot'; throw error; }
        function finite(value, name) {
            var number = Number(value);
            if (!Number.isFinite(number)) invalid(name + ' must be numeric');
            return number;
        }
        function moneyCents(value, name) {
            var number = finite(value, name);
            if (number < 0 || Math.abs(number * 100 - Math.round(number * 100)) > 0.000001) {
                invalid(name + ' must be non-negative money with at most two decimals');
            }
            return Math.round(number * 100);
        }
        var aggregate = String(orderId || '');
        if (!aggregate || !input || typeof input !== 'object' || Array.isArray(input)) invalid('sale snapshot is required');
        if (input.order_id != null && String(input.order_id) !== aggregate) invalid('order_id does not match settlement aggregate');
        if (!/^\d{4}-\d{2}-\d{2}$/.test(String(input.business_date || ''))) invalid('business_date is required');
        if (!input.offline_uuid || !Array.isArray(input.items) || !input.items.length) invalid('offline_uuid and items are required');
        var paymentMethod = input.payment_method || (input.payment && input.payment.method);
        if (typeof paymentMethod !== 'string' || !paymentMethod) invalid('payment method is required');
        var items = input.items.map(function (line, index) {
            if (!line || typeof line !== 'object') invalid('sale line is invalid');
            var quantity = finite(line.quantity, 'line quantity');
            if (!Number.isInteger(quantity) || quantity < 1) invalid('line quantity must be a positive integer');
            var unitCents = line.unit_price_cents == null
                ? moneyCents(line.unit_price, 'line unit price')
                : finite(line.unit_price_cents, 'line unit price cents');
            if (!Number.isInteger(unitCents) || unitCents < 0) invalid('line unit price cents must be a non-negative integer');
            var lineId = String(line.line_id == null ? (line.id == null ? '' : line.id) : line.line_id);
            if (!lineId) invalid('line_id is required');
            if (!line.tax_snapshot || typeof line.tax_snapshot !== 'object' || Array.isArray(line.tax_snapshot)) {
                invalid('complete tax_snapshot is required');
            }
            if (!Number.isInteger(line.tax_snapshot.rate_basis_points) ||
                typeof line.tax_snapshot.exempt !== 'boolean' ||
                typeof line.tax_snapshot.inclusive !== 'boolean' ||
                !Object.prototype.hasOwnProperty.call(line.tax_snapshot, 'menu_rate_basis_points')) {
                invalid('tax_snapshot is incomplete');
            }
            if (!Array.isArray(line.recipe_snapshot)) invalid('recipe_snapshot is required');
            if (typeof line.has_recipe !== 'boolean') invalid('recipe applicability must be explicit');
            if (line.has_recipe === true && !line.recipe_snapshot.length) invalid('recipe snapshot cannot be empty for a recipe item');
            line.recipe_snapshot.forEach(function (part) {
                if (!part || !part.stock_id || !Number.isFinite(Number(part.quantity)) || Number(part.quantity) <= 0) {
                    invalid('recipe snapshot part is invalid');
                }
            });
            var lineType = line.type || line.item_type || 'product';
            var dealSnapshot = line.deal_snapshot;
            if (lineType === 'deal') {
                if (!Array.isArray(dealSnapshot) || !dealSnapshot.length) {
                    invalid('deal line requires an immutable component snapshot');
                }
                dealSnapshot = dealSnapshot.map(function (component) {
                    if (!component || !component.deal_id || !component.deal_version ||
                        !component.deal_name || !Number.isFinite(Number(component.deal_price)) ||
                        !component.product_id || !Number.isInteger(Number(component.quantity || component.qty)) ||
                        Number(component.quantity || component.qty) < 1 ||
                        !['direct', 'recipe'].includes(component.mode) ||
                        !component.tax_facts || typeof component.tax_facts !== 'object' ||
                        typeof component.tax_facts.is_tax_exempt !== 'boolean' ||
                        typeof component.tax_facts.is_third_schedule !== 'boolean' ||
                        !component.tax_facts.company_id ||
                        !Array.isArray(component.recipe_snapshot)) {
                        invalid('deal component snapshot is incomplete');
                    }
                    if (String(component.deal_id) !== String(line.item_id || line.product_id)) {
                        invalid('deal component identity does not match the sale line');
                    }
                    if (component.mode === 'recipe' && !component.recipe_snapshot.length) {
                        invalid('recipe deal component requires its frozen recipe');
                    }
                    if (component.mode === 'direct' && component.recipe_snapshot.length) {
                        invalid('direct deal component cannot carry a recipe');
                    }
                    component.recipe_snapshot.forEach(function (part) {
                        if (!part || !part.stock_id || !Number.isFinite(Number(part.quantity)) || Number(part.quantity) <= 0) {
                            invalid('deal component recipe snapshot is invalid');
                        }
                    });
                    return Object.assign({}, component, {
                        product_id: String(component.product_id),
                        quantity: Number(component.quantity || component.qty),
                        qty: Number(component.quantity || component.qty),
                        recipe_snapshot: component.recipe_snapshot.map(function (part) { return Object.assign({}, part); }),
                        tax_facts: Object.assign({}, component.tax_facts),
                    });
                });
            } else if (dealSnapshot != null) {
                invalid('non-deal line cannot carry a deal snapshot');
            }
            var expectedLine = unitCents * quantity;
            if (line.line_total != null && moneyCents(line.line_total, 'line total') !== expectedLine) {
                invalid('line total does not match quantity and unit price');
            }
            return Object.assign({}, line, {
                line_id: lineId,
                product_id: line.product_id == null ? (line.item_id == null ? null : String(line.item_id)) : String(line.product_id),
                quantity: quantity,
                unit_price_cents: unitCents,
                unit_price: unitCents / 100,
                line_total: expectedLine / 100,
                tax_snapshot: Object.assign({}, line.tax_snapshot),
                recipe_snapshot: line.recipe_snapshot.map(function (part) { return Object.assign({}, part); }),
                deal_snapshot: dealSnapshot || null,
            });
        });
        var totalsIn = input.totals;
        if (!totalsIn || typeof totalsIn !== 'object' || Array.isArray(totalsIn)) invalid('totals are required');
        var subtotal = totalsIn.subtotal_cents == null ? moneyCents(totalsIn.subtotal, 'subtotal') : finite(totalsIn.subtotal_cents, 'subtotal cents');
        var tax = totalsIn.tax_cents == null ? moneyCents(totalsIn.tax_amount, 'tax') : finite(totalsIn.tax_cents, 'tax cents');
        var discount = totalsIn.discount_cents == null ? moneyCents(totalsIn.discount_amount, 'discount') : finite(totalsIn.discount_cents, 'discount cents');
        var total = totalsIn.total_cents == null ? moneyCents(totalsIn.total_amount, 'total') : finite(totalsIn.total_cents, 'total cents');
        [subtotal, tax, discount, total].forEach(function (value) {
            if (!Number.isInteger(value) || value < 0) invalid('all totals must be non-negative integer cents');
        });
        var lineSubtotal = items.reduce(function (sum, line) { return sum + line.unit_price_cents * line.quantity; }, 0);
        if (subtotal !== lineSubtotal || discount > subtotal) invalid('subtotal or discount is inconsistent with immutable lines');
        if (!totalsIn.tax_inclusive && total !== subtotal - discount + tax) invalid('exclusive totals are inconsistent');
        if (items.length > 1 && items.some(item => item.held_offer)) {
            const checked = basketTotals(items,input.business_date,true);
            if (!checked || checked.tax_inclusive !== totalsIn.tax_inclusive || checked.subtotal_cents !== subtotal ||
                checked.discount_cents !== discount || checked.tax_cents !== tax || checked.total_cents !== total)
                invalid('held offer totals are inconsistent');
        } else if (totalsIn.tax_inclusive) {
            var pricing = input.tax_pricing;
            if (!pricing || !Number.isInteger(pricing.rate_basis_points)) invalid('inclusive tax pricing snapshot is required');
            var menuBasis = Number.isInteger(pricing.menu_rate_basis_points)
                ? pricing.menu_rate_basis_points : pricing.rate_basis_points;
            var taxableGross = items.reduce(function (sum, line) {
                return sum + (line.tax_snapshot.exempt ? 0 : line.unit_price_cents * line.quantity);
            }, 0);
            var taxableAfter = subtotal ? taxableGross * (subtotal - discount) / subtotal : 0;
            var exemptAfter = subtotal - discount - taxableAfter;
            var expectedTax = Math.round(taxableAfter * pricing.rate_basis_points / (10000 + menuBasis));
            var expectedTotal = Math.round((exemptAfter +
                taxableAfter * (10000 + pricing.rate_basis_points) / (10000 + menuBasis)) / 100) * 100;
            if (tax !== expectedTax || total !== expectedTotal) invalid('inclusive totals are inconsistent');
        }
        var payment = Object.assign({}, input.payment || {}, {
            method: paymentMethod,
            terminal_id: input.terminal_id == null ? ((input.payment || {}).terminal_id || null) : input.terminal_id,
        });
        if (input.cash_received != null) payment.cash_received_cents = moneyCents(input.cash_received, 'cash received');
        return Object.assign({}, input, {
            order_id: aggregate,
            business_date: String(input.business_date),
            payment_method: paymentMethod,
            payment: payment,
            items: items,
            totals: Object.assign({}, totalsIn, {
                subtotal_cents: subtotal, tax_cents: tax, discount_cents: discount, total_cents: total,
                subtotal: subtotal / 100, tax_amount: tax / 100,
                discount_amount: discount / 100, total_amount: total / 100,
            }),
            immutable_refs: {
                order: Object.assign({}, input.order_ref || {}),
                customer: Object.assign({}, input.customer_ref || {}),
                offline_uuid: String(input.offline_uuid),
            },
            immutable_metadata: {
                occurred_at_ms: input.occurred_at_ms || null,
                terminal_id: input.terminal_id || null,
                delivery_address: input.delivery_address || null,
                tax_pricing: Object.assign({}, input.tax_pricing || {}),
            },
        });
    }
    // Settlement is one atomic domain command. The immutable sale input travels
    // inside that command so a rejected/interrupted settlement can never leave a
    // standalone sale event behind.
    function settleHeldOrder(orderId, sale, settlement, revision) {
        if (!sale || !settlement || !sale.offline_uuid) {
            return Promise.resolve(reject('sale_snapshot_required', 'A complete immutable sale snapshot is required.'));
        }
        var normalized;
        try { normalized = normalizeHeldSaleSnapshot(orderId, sale); }
        catch (error) { return Promise.resolve(reject(error.code || 'invalid_sale_snapshot', error.message)); }
        var payload = Object.assign({}, settlement, {
            sale_snapshot: normalized,
            offline_uuid: sale.offline_uuid,
        });
        return command('order.settle', orderId, payload, revision,
            'order-settle:' + String(sale.offline_uuid)).then(function (result) {
            if (result && result.ok) return result;
            return reject((result && result.error) || 'settlement_rejected',
                (result && result.message) || 'Local Core rejected the order settlement.');
        });
    }
    // kotDocument (optional, Sep 2026): offline KOT rides INSIDE the hold so the
    // shop PC prints the kitchen slip itself; the cloud, receiving the same
    // document in the order.held event, holds its KOT back until the shop PC
    // acks the print (or hands it back / times out). Plain object:
    // { kind:'kot', order_id, order_type, table_label, lines:[{line_id,name,quantity,special_notes}] }.
    function holdOrder(orderId, snapshot, revision, kotDocument) {
        if (!snapshot || String(snapshot.order_id || '') !== String(orderId) ||
            !snapshot.idempotency_key || !snapshot.business_date ||
            !Array.isArray(snapshot.lines) || !snapshot.lines.length ||
            !snapshot.totals || typeof snapshot.totals !== 'object') {
            return Promise.resolve(reject('invalid_hold_snapshot', 'A complete immutable held-order snapshot is required.'));
        }
        var invalidLine = snapshot.lines.some(function (line) {
            if (!line || !line.line_id || !Number.isInteger(line.quantity) || line.quantity < 1 ||
                !Number.isInteger(line.unit_price_cents) || line.unit_price_cents < 0 ||
                !line.tax_snapshot || typeof line.tax_snapshot !== 'object' ||
                !Array.isArray(line.recipe_snapshot) || !Array.isArray(line.deal_snapshot) ||
                !Array.isArray(line.direct_consumption_snapshot) ||
                (line.has_recipe === true && !line.recipe_snapshot.length)) return true;
            if ((line.type || line.item_type) !== 'deal') return line.deal_snapshot.length !== 0;
            return !Array.isArray(line.deal_snapshot) || !line.deal_snapshot.length ||
                line.deal_snapshot.some(function (component) {
                    return !component || !component.deal_id || !component.deal_version ||
                        !component.deal_name || !Number.isFinite(Number(component.deal_price)) ||
                        !component.product_id || !Number.isInteger(Number(component.quantity || component.qty)) ||
                        !['direct', 'recipe'].includes(component.mode) ||
                        !component.tax_facts || !Array.isArray(component.recipe_snapshot) ||
                        (component.mode === 'recipe' && !component.recipe_snapshot.length) ||
                        (component.mode === 'direct' && component.recipe_snapshot.length);
                });
        });
        var totalKeys = ['gross_subtotal_cents', 'item_discount_cents', 'subtotal_cents',
            'tax_cents', 'discount_cents', 'total_cents'];
        if (invalidLine || totalKeys.some(function (key) {
            return !Number.isInteger(snapshot.totals[key]) || snapshot.totals[key] < 0;
        })) {
            return Promise.resolve(reject('invalid_hold_snapshot', 'A held-order line or total snapshot is incomplete.'));
        }
        var holdPayload = { order_snapshot: snapshot };
        if (kotDocument && typeof kotDocument === 'object' && Array.isArray(kotDocument.lines) && kotDocument.lines.length) {
            holdPayload.kot_document = kotDocument;
        }
        return command('order.hold', orderId, holdPayload,
            revision == null ? 0 : revision, 'order-hold:' + String(snapshot.idempotency_key))
            .then(function (result) {
                if (result && result.ok) return result;
                return reject((result && result.error) || 'hold_rejected',
                    (result && result.message) || 'Local Core rejected the held order.');
            });
    }
    // ---- Offline held orders on the counter (Sep 2026) -------------------
    // Pure mappers shared by the sale screen and the node tests. The Local
    // Core `orders` projection row becomes a held-orders API row whose items
    // keep the COMPLETE immutable domain line under `local_line`; settlement is
    // then built from those lines VERBATIM (line ids, prices, tax/recipe/deal/
    // direct-consumption snapshots) because the cloud rejects any sale whose
    // lines differ from the frozen hold (sale_snapshot_conflict) and the
    // settlement normalizer needs explicit recipe applicability on every line.
    function plainClone(value) { return JSON.parse(JSON.stringify(value == null ? null : value)); }
    // The Agent checks the authenticated catalog, scope, lot balance and time. The server verifies signatures.
    // This preview never creates a quote from the editable shopping cart.
    function offerLine(q, quantity, lineId, notes, day, mixed = false, frozen = false) {
        const regular = mixed && q?.id === 0 && q.percent === 0 && q.version === 'regular-v1';
        const signed = mixed ? q?.basket_rule === 'allocated-mix-v1' && /^[a-f0-9]{64}$/.test(q.basket_proof)
            : q?.held_rule === 'allocated-v1' && /^[a-f0-9]{64}$/.test(q.held_proof);
        if (!signed || q.partial_allowed !== true ||
            !/^[a-f0-9]{64}$/.test(q.cash_proof) ||
            !Number.isSafeInteger(q.lot) || !Number.isSafeInteger(quantity) || quantity < 1 ||
            !Number.isSafeInteger(q.units) || quantity > q.units || q.day !== day || !q.product_name ||
            (!frozen && !(q.valid_from_ms <= Date.now() && Date.now() < q.valid_before_ms)) ||
            (!regular && !(q.id > 0 && q.percent > 0 && q.percent < 100))) return null;
        const unit = Math.round(Number(q.unit_price) * 100);
        const gross = unit * quantity;
        const scaled = gross * Math.round(q.percent * 100);
        const discount = Math.round(scaled / 10000);
        const net = gross - discount;
        const basis = q.cash_tax?.basis ?? 0;
        const inclusive = q.stock_mode !== 'exclusive';
        if (!Number.isSafeInteger(scaled) || (!regular && discount < 1) || net < 100 || net % 100 ||
            !Number.isSafeInteger(net * basis) || !Number.isSafeInteger(basis)) return null;
        const tax = inclusive ? Math.round(net * basis / (10000 + basis)) : 100 * Math.round(net * basis / 1000000);
        const recipe = plainClone(q.recipe || []);
        return {
            line: {
                line_id:lineId, type:'product', item_type:'product', product_id:String(q.product_id), item_id:q.product_id,
                name:q.product_name, quantity, special_notes:notes || null,
                unit_price_cents:unit, line_subtotal_cents:gross, net_line_cents:net,
                item_discount:{type:'percentage', value:0, amount_cents:0},
                held_offer:plainClone(q), skip_kitchen:false, has_recipe:recipe.length > 0,
                recipe_snapshot:recipe, direct_consumption_snapshot:[], deal_snapshot:[],
                tax_snapshot:{exempt:!q.cash_tax, rate_basis_points:basis, inclusive,
                    menu_rate_basis_points:q.stock_mode === 'inclusive_card_save' ? q.cash_tax?.basis ?? null : null}
            },
            totals:{gross_subtotal_cents:gross, subtotal_cents:gross, item_discount_cents:0, discount_cents:discount,
                tax_cents:tax, total_cents:net + (inclusive ? 0 : tax), tax_inclusive:inclusive}
        };
    }
    // Round tax once on taxable net. A proportional bill discount would shift
    // part of an exempt product's promotion onto taxable lines.
    function basketTotals(lines, day, frozen = false) {
        if (lines.length < 2 || lines.length > 200 || (!frozen &&
            encodeURIComponent(JSON.stringify(lines.map(({consumed, ...line}) => line))).replace(/%[0-9A-F]{2}/g, 'x').length > 6144)) return null;
        const products = new Set(), lots = new Set(), identities = new Set();
        const mode = lines[0].held_offer?.stock_mode;
        if (!['exclusive','inclusive','inclusive_card_save'].includes(mode)) return null;
        let subtotal = 0, discount = 0, taxable = 0, basis = 0;
        for (const line of lines) {
            const q = line.held_offer;
            const part = offerLine(q,line.quantity,line.line_id,line.special_notes,day,true,frozen);
            if (!part || products.has(String(q.product_id)) || lots.has(q.lot) || identities.has(line.line_id) ||
                !line.line_id || String(q.product_id) !== String(line.product_id) || q.stock_mode !== mode ||
                line.unit_price_cents !== part.line.unit_price_cents || line.name !== q.product_name ||
                line.tax_snapshot?.exempt !== !q.cash_tax) return null;
            products.add(String(q.product_id));
            lots.add(q.lot);
            identities.add(line.line_id);
            subtotal += part.totals.subtotal_cents;
            discount += part.totals.discount_cents;
            if (q.cash_tax) {
                if (q.cash_tax.mode !== mode || q.cash_tax.basis <= 0 || q.cash_tax.basis > 10000 ||
                    (basis && q.cash_tax.basis !== basis)) return null;
                basis = q.cash_tax.basis;
                taxable += part.line.net_line_cents;
            }
        }
        if (!discount || !Number.isSafeInteger(subtotal) || !Number.isSafeInteger(taxable * basis)) return null;
        const inclusive = mode !== 'exclusive';
        const tax = inclusive ? Math.round(taxable * basis / (10000 + basis)) : 100 * Math.round(taxable * basis / 1000000);
        return {subtotal_cents:subtotal, gross_subtotal_cents:subtotal, discount_cents:discount, item_discount_cents:0,
            tax_inclusive:inclusive, tax_cents:tax, total_cents:subtotal-discount+(inclusive ? 0 : tax)};
    }
    function heldRowFromProjection(order, opts) {
        opts = opts || {};
        var id = String(order.order_id || order.id);
        var heldAt = new Date(order.held_at_ms || opts.now_ms || Date.now()).toISOString();
        var items = (order.lines || []).map(function (line) {
            var qty = Number(line.quantity || 0);
            var price = Number(line.unit_price_cents || 0) / 100;
            var recipe = Array.isArray(line.recipe_snapshot) ? plainClone(line.recipe_snapshot) : [];
            var type = line.item_type || line.type || 'product';
            return {
                id: String(line.line_id),
                offer_replacements: order.can_edit_offer ? plainClone(order.line_replacements?.find(
                    choices => choices.line_id === line.line_id)?.choices || []) : [],
                item_id: line.item_id == null ? (line.product_id == null ? null : Number(line.product_id)) : line.item_id,
                item_type: type, item_name: line.name || '',
                quantity: qty, unit_price: price, subtotal: Math.round(qty * price * 100) / 100,
                special_notes: line.special_notes || null,
                is_tax_exempt: !!(line.tax_snapshot && (line.tax_snapshot.exempt || line.tax_snapshot.is_tax_exempt)),
                item_discount_type: (line.item_discount && line.item_discount.type) || 'percentage',
                item_discount_value: Number((line.item_discount && line.item_discount.value) || 0),
                has_recipe: line.has_recipe == null ? recipe.length > 0 : !!line.has_recipe,
                recipe_snapshot: recipe,
                deal_snapshot: type === 'deal' && Array.isArray(line.deal_snapshot) ? plainClone(line.deal_snapshot) : null,
                skip_kitchen: !!line.skip_kitchen,
                kot_printed_at: order.kot_job_id ? heldAt : null,
                local_line: plainClone(line),
            };
        });
        var meta = order.immutable_metadata || {};
        // The frozen gross discount includes line discounts. Settlement already
        // accounts for each line separately, so restore just the bill portion.
        var totals = order.totals || {};
        var itemDiscount = (order.lines || []).reduce(function (sum,line) {
            return sum + Number(line.item_discount && line.item_discount.amount_cents || 0);
        },0);
        var billDiscount = Math.max(0, Number(totals.discount_cents || 0) - itemDiscount) / 100;
        var tableId = order.table_id == null ? null : order.table_id;
        return {
            delegated_elsewhere: items.some(item => {
                const d = item.local_line?.held_offer?.delegate;
                return d && (d.user_id !== opts.user_id || d.drawer !== opts.drawer);
            }),
            mixed_offer: !!order.lines?.[0]?.held_offer && items.length > 1,
            held_promo: !!order.lines?.[0]?.held_offer,
            frozen_offer_totals: order.lines?.[0]?.held_offer ? plainClone(totals) : null,
            offer_replacements: plainClone(order.offer_replacements || []),
            offer_missing_tickets: plainClone(order.offer_missing_tickets || []),
            stop_ticket: order.stop_ticket, replacement_ticket: order.replacement_ticket,
            can_confirm_offer: order.can_confirm_offer === true,
            can_edit_offer: order.can_edit_offer === true,
            can_void_kot: order.can_void_kot === true,
            kitchen_pending: order.kitchen_pending === true || (!!order.lines?.[0]?.held_offer &&
                opts.revision !== 1 && !(opts.revision === 3 && order.offer_received === true)),
            void_ticket: order.void_ticket || null,
            can_confirm_void: order.can_confirm_void === true,
            can_reduce_pair: order.can_reduce_pair === true,
            can_reduce_partial: order.can_reduce_partial === true,
            can_repeat_line: order.can_repeat_line === true,
            can_repeat_note: order.can_repeat_note === true,
            can_repeat_pair: order.can_repeat_pair === true,
            id: id, local: true, local_order_id: id, local_revision: Number(opts.revision || 0),
            business_date: order.business_date || null,
            order_number: 'L-' + id.replace(/-/g, '').slice(-4).toUpperCase(),
            status: 'held', order_type: order.order_type || 'takeaway',
            table_id: tableId,
            table: tableId == null ? null : {
                id: tableId,
                table_number: typeof opts.table_number === 'function' ? opts.table_number(tableId) : String(tableId),
                occupied_since: heldAt
            },
            items: items,
            total_amount: Number((order.totals && order.totals.total_cents) || 0) / 100,
            discount_type: billDiscount ? (meta.discount_type || 'amount') : null,
            discount_value: order.lines?.[0]?.held_offer ? billDiscount : (billDiscount ? Number(meta.discount_value ?? billDiscount) : 0),
            discount_amount: billDiscount,
            kitchen_notes: order.kitchen_notes || meta.kitchen_notes || null,
            priority: !!(order.priority || meta.priority),
            customer_id: order.customer_ref ? (order.customer_ref.id || null) : null,
            customer_name: order.customer_ref ? (order.customer_ref.name || null) : (order.customer_name || null),
            customer_phone: order.customer_ref ? (order.customer_ref.phone || null) : (order.customer_phone || null),
            delivery_address: order.delivery_address || meta.delivery_address || null,
            kot_sent_at: order.kot_job_id ? heldAt : null, kot_print_count: order.kot_job_id ? 1 : 0,
            source: 'shop_pc', held_by_user_id: order.held_by_user_id || null,
            staff_name: order.waiter_name || meta.waiter_name || opts.staff_fallback || 'Shop PC',
            created_at: heldAt, online_payment_awaited_at: null,
        };
    }
    // Settlement lines + totals for a shop-PC held row. Tax follows the rates
    // frozen at hold time (the cloud compares each line's tax_snapshot with the
    // held one), so a card settlement of an offline order keeps the hold rate.
    function settlementFromHeldRow(heldRow, opts) {
        opts = opts || {};
        var lines = (heldRow && heldRow.items || []).map(function (item) { return item && item.local_line; });
        if (!lines.length || lines.some(function (line) { return !line; })) return null;
        var items = lines.map(function (line) {
            var type = line.type || line.item_type || 'product';
            var recipe = Array.isArray(line.recipe_snapshot) ? plainClone(line.recipe_snapshot) : [];
            var unitCents = Number(line.unit_price_cents);
            var quantity = Number(line.quantity);
            return {
                line_id: String(line.line_id),
                product_id: line.product_id == null ? null : String(line.product_id),
                item_id: line.item_id == null ? (line.product_id == null ? null : line.product_id) : line.item_id,
                name: String(line.name || '').trim(),
                quantity: quantity,
                unit_price_cents: unitCents,
                unit_price: unitCents / 100,
                line_total: unitCents * quantity / 100,
                type: type, item_type: type,
                is_tax_exempt: !!(line.tax_snapshot && line.tax_snapshot.exempt),
                _manual: line.product_id == null,
                special_notes: line.special_notes || null,
                item_discount_type: (line.item_discount && line.item_discount.type) || 'percentage',
                item_discount_value: Number((line.item_discount && line.item_discount.value) || 0),
                has_recipe: recipe.length > 0,
                recipe_snapshot: recipe,
                deal_snapshot: type === 'deal' && Array.isArray(line.deal_snapshot) ? plainClone(line.deal_snapshot) : null,
                direct_consumption_snapshot: Array.isArray(line.direct_consumption_snapshot) ? plainClone(line.direct_consumption_snapshot) : [],
                ...(line.held_offer ? {held_offer:plainClone(line.held_offer)} : {}),
                tax_snapshot: plainClone(line.tax_snapshot),
            };
        });
        if (items.some(function (item) {
            return !item.name || !Number.isInteger(item.quantity) || item.quantity < 1 ||
                !Number.isInteger(item.unit_price_cents) || item.unit_price_cents < 0 ||
                !item.tax_snapshot || !Number.isInteger(item.tax_snapshot.rate_basis_points) ||
                typeof item.tax_snapshot.exempt !== 'boolean' || typeof item.tax_snapshot.inclusive !== 'boolean' ||
                !Object.prototype.hasOwnProperty.call(item.tax_snapshot, 'menu_rate_basis_points') ||
                (item.type === 'deal' && (!Array.isArray(item.deal_snapshot) || !item.deal_snapshot.length));
        })) return null;
        var first = items[0].tax_snapshot;
        var inclusive = !!first.inclusive;
        var rateBasis = first.rate_basis_points;
        var menuBasis = Number.isInteger(first.menu_rate_basis_points) ? first.menu_rate_basis_points : rateBasis;
        var subtotal = items.reduce(function (sum, item) { return sum + item.unit_price_cents * item.quantity; }, 0);
        // Item-level discounts frozen on the counter's own hold fold into the
        // bill discount (the settlement normalizer knows only subtotal/discount).
        var frozenItemDiscount = lines.reduce(function (sum, line) {
            return sum + Math.round(Number((line.item_discount && line.item_discount.amount_cents) || 0));
        }, 0);
        var discount = Math.max(0, Math.min(subtotal, Math.round(Number(opts.discount_cents || 0)) + frozenItemDiscount));
        if (items[0].held_offer) {
            const frozen = heldRow.frozen_offer_totals;
            if (items.length > 1) {
                const checked = basketTotals(items,heldRow.business_date,true);
                if (!checked || checked.tax_cents !== frozen?.tax_cents || checked.total_cents !== frozen?.total_cents) return null;
            }
            const pricing = items.find(item => !item.tax_snapshot.exempt)?.tax_snapshot || first;
            if (heldRow.kitchen_pending || !frozen || frozen.subtotal_cents !== subtotal ||
                frozen.discount_cents !== discount || frozen.tax_inclusive !== inclusive) return null;
            return {items, totals:{subtotal:subtotal/100, discount_amount:discount/100,
                tax_amount:frozen.tax_cents/100, total_amount:frozen.total_cents/100, tax_inclusive:inclusive},
                tax_pricing:{inclusive, rate_basis_points:pricing.rate_basis_points, menu_rate_basis_points:pricing.menu_rate_basis_points}};
        }
        var taxableGross = items.reduce(function (sum, item) {
            return sum + (item.tax_snapshot.exempt ? 0 : item.unit_price_cents * item.quantity);
        }, 0);
        var taxableAfter = subtotal ? taxableGross * (subtotal - discount) / subtotal : 0;
        var tax, total;
        if (inclusive) {
            var exemptAfter = subtotal - discount - taxableAfter;
            tax = Math.round(taxableAfter * rateBasis / (10000 + menuBasis));
            total = Math.round((exemptAfter + taxableAfter * (10000 + rateBasis) / (10000 + menuBasis)) / 100) * 100;
        } else {
            tax = Math.round(items.reduce(function (sum, item) {
                if (item.tax_snapshot.exempt) return sum;
                var share = subtotal ? (subtotal - discount) / subtotal : 1;
                return sum + item.unit_price_cents * item.quantity * share * item.tax_snapshot.rate_basis_points / 10000;
            }, 0));
            total = subtotal - discount + tax;
        }
        return {
            items: items,
            totals: {
                subtotal: subtotal / 100, discount_amount: discount / 100, tax_amount: tax / 100,
                total_amount: total / 100, tax_inclusive: inclusive,
            },
            tax_pricing: {
                inclusive: inclusive, rate_basis_points: rateBasis,
                menu_rate_basis_points: Number.isInteger(first.menu_rate_basis_points) ? first.menu_rate_basis_points : null,
            },
        };
    }
    var api = {
        version: 1, available: true, request: cloudFirst, command: command, query: query,
        offlineHeld: { basketTotals:basketTotals, offerLine:offerLine, rowFromProjection: heldRowFromProjection, settlementFromRow: settlementFromHeldRow },
        normalizeHeldSaleSnapshot: normalizeHeldSaleSnapshot,
        normalizeSettlementSnapshot: normalizeHeldSaleSnapshot,
        heldOrder: {
            voidKitchen: function (order, confirmed) {
                if (confirmed !== true || !order?.local || order.items?.length !== 1)
                    return Promise.resolve(reject('void_pending','Check the original ticket.'));
                if (order.void_ticket && order.can_confirm_void && order.local_revision === 2)
                    return command('order.cancel', String(order.id), {
                        business_date:order.business_date, void_ticket:order.void_ticket, kitchen_received:true, prepared_quantity:0,
                    }, 2, 'void-confirm:' + order.id);
                if (!order.void_ticket && order.can_void_kot && order.local_revision === 1 && order.voidReason?.trim())
                    return command('order.line.correct', String(order.id), {
                        business_date:order.business_date, repeat_line_id:String(order.items[0].id), reduce_by:order.items[0].quantity,
                        confirmed_unprepared:true, prepared_quantity:0, void_reason:order.voidReason.trim(),
                    }, 1, 'void-request:' + order.id);
                return Promise.resolve(reject('void_pending','Check the kitchen stop.'));
            },
            offerAction: function (order, action, ticket, reference, lineId) {
                const rejectEdit = () => Promise.resolve(reject('offer_unavailable','Refresh the original held order.'));
                if (!order?.local || !order.held_promo) return rejectEdit();
                const day = order.business_date;
                if (action === 'evidence' && order.offer_missing_tickets.includes(ticket) &&
                    typeof reference === 'string' && reference.trim().length >= 3 && reference.trim().length <= 80)
                    return command('print.complete', 'kot:' + ticket, {kind:'kot', order_id:ticket, kitchen_received:true,
                        receipt_reference:reference.trim()}, 0, 'offer-print:' + ticket);
                if (action === 'confirm' && order.local_revision === 2 && order.can_confirm_offer && order.stop_ticket &&
                    !order.offer_missing_tickets.length)
                    return command('order.line.correct', String(order.id), {business_date:day, kitchen_received:true,
                        stop_ticket:order.stop_ticket, ...(order.replacement_ticket ? {replacement_ticket:order.replacement_ticket} : {})},
                        2, 'offer-received:' + order.id);
                if (action !== 'swap' || order.local_revision !== 1 || !order.can_edit_offer) return rejectEdit();
                const old = order.mixed_offer ? order.items.find(item => item.id === lineId) : order.items[0];
                if (!old) return rejectEdit();
                const q = (order.mixed_offer ? old.offer_replacements : order.offer_replacements).find(row => row.lot === ticket);
                const next = offerLine(q, old.quantity, 'swap-' + order.id, old.special_notes, day,order.mixed_offer);
                if (!next || q.lot === old.local_line.held_offer.lot || order.items.some(i=>String(i.item_id)===String(q.product_id)) ||
                    (order.mixed_offer && !basketTotals(order.items.map(i=>i.id===lineId ?
                        {...next.line,line_id:'swap-'+'0'.repeat(32),line_uid:'swap-'+'0'.repeat(32)} : i.local_line),day))) return rejectEdit();
                return command('order.line.correct', String(order.id), {business_date:day, repeat_line_id:String(old.id),
                    confirmed_unprepared:true, replacement_line:next.line}, 1, 'offer-swap:' + order.id + ':' + q.lot);
            },
            reducePair: function (order, confirmedUnprepared, reduceBy = 1, lineId) {
                const item = order?.mixed_offer ? order.items.find(i => i.id === lineId) : order?.items?.[0];
                const original = item?.quantity;
                if (confirmedUnprepared !== true || !order?.local || order.local_revision !== 1 ||
                    !(order.mixed_offer ? order.can_edit_offer : (original === 2 ? order.can_reduce_pair : order.can_reduce_partial)) ||
                    !Number.isSafeInteger(original) || !Number.isSafeInteger(reduceBy) ||
                    reduceBy < 1 || reduceBy >= original ||
                    (order.mixed_offer ? !basketTotals(order.items.map(i=>i.id===lineId ?
                        {...i.local_line, quantity:original-reduceBy} : i.local_line),order.business_date) : order.items?.length !== 1)) {
                    return Promise.resolve(reject('correction_unavailable', 'Review the printed quantity.'));
                }
                return command('order.line.correct', String(order.id), {
                    repeat_line_id:String(item.id), business_date:order.business_date, reduce_by:reduceBy, confirmed_unprepared:true,
                }, 1, 'reduce-pair:' + order.id + ':2');
            },
            repeatLine: function (order, quantity, note) {
                if (!order || !order.local || !order.can_repeat_line || !Number.isInteger(order.local_revision) || order.local_revision < 1 ||
                    !order.items || order.items.length !== order.local_revision) return Promise.resolve(reject('repeat_unavailable', 'Refresh this held order.'));
                if (quantity === undefined) quantity = 1;
                if (quantity !== 1 && !(quantity === 2 && order.can_repeat_pair === true)) {
                    return Promise.resolve(reject('repeat_unavailable', 'Refresh this held order.'));
                }
                var addition = {
                    repeat_line_id: String(order.items[0].id), business_date: order.business_date,
                };
                if (note !== undefined) {
                    if (!order.can_repeat_note || typeof note !== 'string' || !note.trim()) {
                        return Promise.resolve(reject('repeat_unavailable', 'Check the extra item instructions.'));
                    }
                    const original = order.items[0].special_notes;
                addition.addition_note = (original ? original + ', ' : '') + note.trim();
                if (Array.from(addition.addition_note).length > 80) {
                    return Promise.resolve(reject('repeat_unavailable', 'Keep combined instructions within 80 characters.'));
                }
                }
                if (quantity === 2) addition.repeat_quantity = 2;
                return command('order.line.add', String(order.id), addition, order.local_revision, 'repeat-line:' + order.id + ':' + (order.local_revision + 1));
            },
            hold: holdOrder, open: flow('order.open'), addLine: flow('order.line.add'),
            consumeLine: flow('order.line.consume'), claim: flow('order.claim'),
            settle: flow('order.settle'), settleWithSale: settleHeldOrder,
            cancel: flow('order.cancel')
        },
        table: {
            claim: flow('table.claim'), release: flow('table.release'),
            shift: function (from, to, orderId, revision) {
                // A shift is one order-aggregate transition. Release+claim could
                // strand the order without a table if the second append rejected.
                return command('table.shift', orderId, {
                    order_id: orderId, source_table_id: from,
                    target_table_id: to, table_aggregate_id: String(to)
                }, revision);
            }
        },
        kot: { request: flow('print.enqueue') },
        customer: {
            upsert: flow('customer.upsert'), khata: flow('khata.debit'),
            wasooli: flow('wasooli.record'), refund: flow('refund.record')
        },
        inventory: { set: flow('stock.set'), adjust: flow('stock.adjust') },
        cash: { open: flow('cash.open'), expense: flow('cash.expense'), close: flow('cash.close') },
        staff: { start: flow('staff.start'), end: flow('staff.end') },
        printQueue: {
            enqueue: flow('print.enqueue'), claim: flow('print.claim'),
            complete: flow('print.complete'), fail: flow('print.fail')
        },
        external: function (url, options) { return cloudFirst({ url: url, options: options, external: true }); },
        bindForm: function (form, commandFactory) {
            if (!form || form.__nestPosLocalBound) return;
            form.__nestPosLocalBound = true;
            form.addEventListener('submit', function (event) {
                if (event.defaultPrevented) return;
                event.preventDefault();
                var values = {};
                new FormData(form).forEach(function (value, key) { values[key] = value; });
                var commandSpec = commandFactory(values, form);
                cloudFirst({
                    url: form.action, options: { method: form.method || 'POST', body: new FormData(form),
                        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } },
                    command: commandSpec
                }).then(function (result) {
                    if (result && result.state === 'cloud') window.location.assign(result.redirect || form.action);
                });
            });
        }
    };
    Object.defineProperty(window, 'NestPosLocal', { value: Object.freeze(api), configurable: false });

    var badge = document.createElement('div');
    badge.id = 'tn-local-core-state';
    badge.setAttribute('aria-live', 'polite');
    badge.style.cssText = 'display:none;position:fixed;right:10px;bottom:10px;z-index:2147483647;padding:5px 9px;border-radius:7px;background:#92400e;color:#fff;font:700 11px system-ui';
    badge.textContent = 'LOCAL';
    window.addEventListener('nestpos:local-core-state', function (event) {
        var state = event.detail && event.detail.state;
        badge.style.display = state === 'cloud' ? 'none' : 'block';
        badge.textContent = state === 'pending' ? 'LOCAL · PENDING' : state === 'rejected' ? 'LOCAL · REJECTED' : 'LOCAL';
        badge.style.background = state === 'rejected' ? '#991b1b' : state === 'local' ? '#166534' : '#92400e';
    });
    function number(value) { var n = Number(value); return Number.isFinite(n) ? n : 0; }
    function cents(value) { return Math.round(number(value) * 100); }
    function bindMarkedForms() {
        document.querySelectorAll('form[data-local-core-command]').forEach(function (form) {
            api.bindForm(form, function (values) {
                var type = form.getAttribute('data-local-core-command');
                var aggregate = form.getAttribute('data-local-core-aggregate') ||
                    values[form.getAttribute('data-local-core-aggregate-field') || 'id'] || id('aggregate');
                var payload = Object.assign({}, values);
                if (type === 'stock.adjust' && values.type === 'set') {
                    type = 'stock.set'; payload = { quantity: number(values.quantity) };
                } else if (type === 'stock.adjust') payload = { delta: values.type === 'remove' ? -number(values.quantity) : number(values.quantity) };
                if (type === 'stock.set') payload = { quantity: number(values.quantity) };
                if (type === 'cash.open') payload = { business_date: form.getAttribute('data-business-date'), opening_cents: cents(values.opening_cash) };
                if (type === 'cash.expense') payload = { business_date: form.getAttribute('data-business-date'), amount_cents: cents(values.amount), note: values.note || '' };
                if (type === 'cash.close') {
                    payload = { business_date: form.getAttribute('data-business-date'), counted_cents: cents(values.counted_cash || values.cash_in_hand || 0) };
                    if (values.counter_preview) payload.counter_preview = values.counter_preview;
                }
                if (type === 'refund.record') {
                    var amount = 0, lines = [];
                    form.querySelectorAll('[data-local-refund-line]').forEach(function (input) {
                        if (number(input.value) <= 0) return;
                        amount += number(input.value) * number(input.getAttribute('data-unit-price'));
                        lines.push(input.getAttribute('data-local-refund-line'));
                    });
                    payload = { order_id: form.getAttribute('data-order-id'), amount_cents: cents(amount),
                        method: values.refund_method, line_ids: lines };
                }
                return { type: type, aggregate_id: aggregate, payload: payload };
            });
        });
    }
    document.addEventListener('DOMContentLoaded', function () { document.body.appendChild(badge); if (!desktop.localCore.counterOnly) bindMarkedForms(); });
}(window, document));
