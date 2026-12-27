<?php

namespace Tests\Feature;

use Tests\TestCase;

class PosLiveVideoIssueRegressionTest extends TestCase
{
    public function test_domain_notice_sits_outside_the_scrollable_main_in_both_pos_layouts(): void
    {
        foreach (['pos-app.blade.php', 'fbr-pos-app.blade.php'] as $file) {
            $blade = file_get_contents(resource_path('views/layouts/'.$file));
            $notice = strpos($blade, '<x-domain-move-notice />');
            $main = strpos($blade, '<main class=');

            $this->assertNotFalse($notice);
            $this->assertNotFalse($main);
            $this->assertLessThan($main, $notice, $file.' must render the fixed notice before scrollable main');
            $this->assertSame(1, substr_count($blade, '<x-domain-move-notice />'));
        }
    }

    public function test_restaurant_payment_retries_once_with_the_same_idempotency_key(): void
    {
        $blade = file_get_contents(resource_path('views/pos/universal.blade.php'));
        $start = strpos($blade, 'async processPayment(method)');
        $end = strpos($blade, 'async processPaymentManual(', $start);
        $payment = substr($blade, $start, $end - $start);

        // Reserve a key once. An unsent draft may be corrected, but a lost
        // response must keep the original key and contact for the retry.
        $this->assertSame(1, substr_count($payment, 'this._newOfflineUuid()'));
        $this->assertStringContainsString('if (!this.payAttemptUuid) this._editablePayKey = this.payAttemptUuid = this._newOfflineUuid()', $payment);
        $this->assertStringContainsString('this._editablePayKey = null;', $payment);
        $this->assertStringContainsString('const holdRequest = () => this.fetchWithTimeout', $payment);
        $this->assertSame(2, substr_count($payment, 'holdRes = await holdRequest()'));
        $this->assertStringContainsString('window.TXT.pay_network_retry', $payment);
        $this->assertStringContainsString('this.showPayModal = true', $payment);
        $this->assertStringNotContainsString('check console (F12)', $payment);
    }

    public function test_customer_search_keeps_selection_until_an_explicit_replacement_or_clear(): void
    {
        foreach (['pos', 'fbr-pos'] as $panel) {
            $blade = file_get_contents(resource_path("views/{$panel}/universal.blade.php"));
            $input = substr($blade, strpos($blade, '        onCustomerPhoneInput() {'));
            $input = strstr($input, "\n        },", true);
            $clear = substr($blade, strpos($blade, '        clearCustomerInput() {'));
            $clear = strstr($clear, "\n        },", true);

            // Search edit or a browser's native search-field reset is not a
            // customer removal. The separate clear control is intentional.
            $this->assertStringContainsString('this.searchCustomerByPhone(q)', $input);
            $this->assertStringNotContainsString('this.selectedCustomer =', $input);
            $this->assertStringNotContainsString('this.clearCustomerInput()', $input);
            $this->assertStringContainsString('this.selectedCustomer = null', $clear);
            $this->assertStringContainsString('this.customerAddresses = []', $clear);
            $this->assertStringContainsString("this.selectedDeliveryAddress = ''", $clear);
            $this->assertStringContainsString('window.TNPosPhone.contactLocked(this)', $clear);
            $this->assertStringContainsString('@click="if (window.TNPosPhone.canSwitch($data, null)) { clearCustomerInput(); window.TNPosPhone.clearPicker($data) }"', $blade);
            $this->assertStringContainsString('ui.showCustomerPicker = false;', file_get_contents(public_path('js/pos-phone-identity.js')));

            $method = strpos($blade, '        async selectCustomerWithStats(');
            $this->assertNotFalse($method);
            $enrichment = substr($blade, $method);
            $enrichment = strstr($enrichment, "\n        },", true);
            $guard = strpos($enrichment, 'if (this.selectedCustomer !== selected || selected.phone !== lookupPhone || Number(data.customer?.id) !== Number(c.id)) return;');
            $this->assertNotFalse($guard);
            $this->assertLessThan(strpos($enrichment, 'this.customerStats = data.stats'), $guard);
            $this->assertLessThan(strpos($enrichment, 'this.selectedCustomer.address = data.customer.address'), $guard);
        }
    }
}
