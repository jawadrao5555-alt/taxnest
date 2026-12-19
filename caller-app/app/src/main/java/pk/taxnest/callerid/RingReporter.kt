package pk.taxnest.callerid

import android.content.Context
import android.util.Log
import org.json.JSONObject
import kotlin.concurrent.thread

/** Shared SIM/plus/Play durable transport; detection rules remain in RingCoordinator. */
object RingReporter {
    private val deliveryLock = Any()
    private fun outbox(ctx: Context) = RingOutbox(ctx.noBackupFilesDir)
    private fun lanScope(ctx: Context): String = if (LanClient.isPaired(ctx))
        RingOutbox.scope((Prefs.lanHost(ctx)?.trim() ?: "") + "|" + (Prefs.lanToken(ctx) ?: "")) else ""

    /** Persist before network/dedupe acknowledgement, even in a short-lived receiver. */
    fun report(context: Context, rawPhone: String?, rawName: String?, source: String,
               receivedToken: String? = Prefs.token(context), fromTelephony: Boolean = false) {
        val ctx = context.applicationContext
        val token = receivedToken ?: return
        val phone = rawPhone?.replace(Regex("[^+0-9]"), "")?.takeIf { it.length >= 9 }?.take(40) ?: ""
        val name = rawName?.trim()?.take(120) ?: ""
        if (phone.isEmpty() && name.isEmpty()) return
        try {
            synchronized(Prefs.accountLock) {
                if (Prefs.token(ctx) != token) return
                // Adopt an existing working pairing once; credential changes thereafter require re-pairing.
                if (LanClient.isPaired(ctx) && Prefs.lanAccountScope(ctx) == null)
                    Prefs.setLanAccountScope(ctx, RingOutbox.scope(token))
                val box = outbox(ctx)
                val scope = RingOutbox.scope(token)
                val now = System.currentTimeMillis()
                if (fromTelephony) {
                    val saved = box.enqueueTelephony(scope, lanScope(ctx), rawPhone, now) {
                        RingCoordinator.markTelephonyRing(ctx)
                    }
                    if (!saved) return
                } else {
                    box.enqueue(scope, lanScope(ctx), phone, name,
                        if (source == "whatsapp") "whatsapp" else "sim", now)
                }
                // Schedule BEFORE trying a lane: process death must not strand the snapshot.
                RingRetryJob.schedule(ctx)
            }
            drain(ctx)
        } catch (e: Exception) {
            // No phone/name/token in diagnostics. Never silently overwrite a corrupt/full queue.
            Log.w("CallerOutbox", "Ring persistence/delivery needs attention", e)
        }
    }

    /** Bounded drain; retries retain original identity/time. true means more work remains. */
    fun drain(context: Context, stopped: () -> Boolean = { false }): Boolean = synchronized(deliveryLock) drainLock@ {
        val ctx = context.applicationContext
        val token = Prefs.token(ctx) ?: return@drainLock false
        val scope = RingOutbox.scope(token)
        val box = outbox(ctx)
        try {
            val pending = synchronized(Prefs.accountLock) {
                if (Prefs.token(ctx) != token) return@drainLock false
                box.pending(scope, System.currentTimeMillis())
            }
            for (event in pending.take(5)) {
                if (stopped() || Prefs.token(ctx) != token) break
                val now = System.currentTimeMillis()
                val lanReady = event.mayUseLan(lanScope(ctx), now) && Prefs.featureEnabled(ctx)
                val cloudFirst = !lanReady || LanClient.looksOnline(ctx)
                val result = if (!cloudFirst && postLan(ctx, event)) {
                    RingDeliveryPolicy.Result.DELIVERED
                } else {
                    val cloud = postCloud(token, event)
                    // Explicit disabled/plan/revocation responses never fall through to LAN.
                    if (cloud == RingDeliveryPolicy.Result.RETRY && cloudFirst && lanReady &&
                        Prefs.token(ctx) == token && postLan(ctx, event)) RingDeliveryPolicy.Result.DELIVERED else cloud
                }
                synchronized(Prefs.accountLock) {
                if (Prefs.token(ctx) != token) return@drainLock false
                when (result) {
                    RingDeliveryPolicy.Result.DELIVERED -> {
                        box.acknowledge(scope, event.uuid, now)
                        Prefs.setLastSentAt(ctx, now)
                        Prefs.setFeatureEnabled(ctx, true)
                    }
                    RingDeliveryPolicy.Result.DENIED -> {
                        // Feature/package is authoritative. Do not backlog calls made while disabled.
                        box.clear(scope, now)
                        Prefs.setFeatureEnabled(ctx, false)
                        return@drainLock false
                    }
                    RingDeliveryPolicy.Result.UNAUTHORIZED -> {
                        box.clear(scope, now)
                        Prefs.setToken(ctx, null)
                        return@drainLock false
                    }
                    RingDeliveryPolicy.Result.DROP -> box.acknowledge(scope, event.uuid, now)
                    RingDeliveryPolicy.Result.RETRY -> return@drainLock true
                }
                }
            }
            synchronized(Prefs.accountLock) {
                if (Prefs.token(ctx) != token) return@drainLock false
                box.pending(scope, System.currentTimeMillis()).isNotEmpty()
            }
        } catch (e: Exception) {
            Log.w("CallerOutbox", "Saved queue recovery needs attention", e)
            true
        }
    }

    private fun postCloud(token: String, event: RingOutbox.Event): RingDeliveryPolicy.Result {
        val payload = JSONObject().put("phone", event.phone.ifEmpty { null } ?: JSONObject.NULL)
            .put("name", event.name.ifEmpty { null } ?: JSONObject.NULL).put("source", event.source)
            .put("at", event.at).put("uuid", event.uuid)
        val (code, body) = ApiClient.post("/ring", payload, token)
        val accepted = if (body != null && body.has("accepted") && !body.isNull("accepted")) body.optBoolean("accepted") else null
        return RingDeliveryPolicy.cloud(code, body?.optBoolean("ok") == true, accepted, body?.optString("reason") ?: "")
    }

    private fun postLan(ctx: Context, event: RingOutbox.Event): Boolean {
        val ok = try { LanClient.ring(ctx, event.uuid, event.phone.ifEmpty { null }, event.name.ifEmpty { null }, event.source, expectedPairing = event.lanScope) }
            catch (_: Exception) { false }
        if (ok) Prefs.setLanLastOkAt(ctx, System.currentTimeMillis())
        return ok
    }

    fun reportAsync(context: Context, rawPhone: String?, rawName: String?, source: String) {
        val token = Prefs.token(context) ?: return
        thread(name = "caller-ring-post") { report(context, rawPhone, rawName, source, token) }
    }

    fun resume(context: Context) {
        val ctx = context.applicationContext
        if (Prefs.token(ctx) == null) return
        thread(name = "caller-ring-recover") {
            if (drain(ctx)) RingRetryJob.schedule(ctx)
        }
    }
}
