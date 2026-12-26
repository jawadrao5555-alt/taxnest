package pk.taxnest.rider

import android.content.Context
import android.content.SharedPreferences
import org.json.JSONArray
import org.json.JSONObject

/**
 * Durable offline completion outbox (Task #1508).
 *
 * Each pending confirmation is stored as a JSON object with all fields needed
 * for the POST /deliveries/{id}/delivered payload.  The outbox is persisted in
 * SharedPreferences so it survives process death.  WorkManager drains it.
 *
 * Entry schema:
 *   {
 *     "txn_id": 12345,
 *     "client_event_id": "uuid-v4",
 *     "place_type": "home"|"business"|"other",
 *     "place_label": "optional label or empty",
 *     "lat": 31.5204,
 *     "lng": 74.3587,
 *     "accuracy_m": 12,
 *     "captured_at": 1720000000000,
 *     "assignment_revision": "opaque-server-token"
 *   }
 *
 * Duplicate success is a normal 2xx response. Permanent assignment/validation
 * errors with a payment are held for receipt review. A rejected GPS fix stays for explicit rider review.
 * gps_not_synced and network/server errors stay eligible for automatic retry.
 */
object DeliveryOutbox {

    private const val FILE = "delivery_outbox"
    private const val KEY = "pending"
    private fun sp(c: Context): SharedPreferences =
        c.applicationContext.getSharedPreferences(FILE, Context.MODE_PRIVATE)

    private fun load(c: Context) = try {
        DeliveryEvents(JSONArray(sp(c).getString(KEY, "[]") ?: "[]"))
    } catch (_: Exception) { null } // Never overwrite unreadable collection evidence.

    private fun owner(token: String) = token.substringBefore('|')
    private fun update(c: Context, token: String, change: (DeliveryEvents) -> Boolean): Boolean =
        synchronized(Prefs.sessionLock) {
            if (token.isBlank() || token != Prefs.token(c)) return@synchronized false
            val events = load(c) ?: return@synchronized false
            change(events) && sp(c).edit().putString(KEY, events.rows.toString()).commit()
        }

    // A reservation lives in the same private commit as its first cash event.
    // Session rotation cannot recover a different phone's collection authority.
    private fun slot(token: String) = "dispatch-" + java.security.MessageDigest.getInstance("SHA-256")
        .digest(token.toByteArray()).joinToString("") { "%02x".format(it) }

    fun dispatch(c: Context, token: String): JSONObject? = synchronized(Prefs.sessionLock) {
        if (token != Prefs.token(c)) return@synchronized null
        sp(c).getString(slot(token), null)?.let {
            runCatching { JSONObject(it) }.getOrElse { JSONObject().put("blocked", true) }
        }
    }

    fun saveDispatch(c: Context, token: String, row: JSONObject): Boolean = synchronized(Prefs.sessionLock) {
        if (token != Prefs.token(c)) return@synchronized false
        val old = dispatch(c, token)
        if (old != null && (old.optString("key") != row.optString("key") ||
                old.has("used") || old.has("departed_ms"))) return@synchronized false
        sp(c).edit().putString(slot(token), row.toString()).commit()
    }

    fun enqueue(c: Context, token: String, entry: JSONObject): Boolean = synchronized(Prefs.sessionLock) {
        if (token.isBlank() || token != Prefs.token(c)) return@synchronized false
        val events = load(c) ?: return@synchronized false
        val grant = dispatch(c, token)
        if (completed(c, entry.optInt("txn_id"))) return@synchronized false
        val edit = sp(c).edit()
        if (grant?.optBoolean("blocked") == true) return@synchronized false
        if (grant != null && grant.getJSONObject("card").optInt("id") == entry.optInt("txn_id")) {
            val card = grant.getJSONObject("card")
            val left = grant.optLong("departed_ms")
            val at = entry.optLong("captured_at")
            val due = card.optString("amount").toBigDecimalOrNull() ?: return@synchronized false
            if (grant.has("used") || left <= 0 || at !in left..grant.optLong("until_ms") ||
                System.currentTimeMillis() !in left..grant.optLong("until_ms") ||
                card.optString("assignment_revision") != entry.optString("assignment_revision") ||
                entry.optString("received_amount").toBigDecimalOrNull()?.compareTo(due) != 0) return@synchronized false
            entry.put("offline_key", grant.getString("key")).put("departed_ms", left)
            edit.putString(slot(token), grant.put("used", true).toString())
        }
        events.insert(owner(token), entry) && edit.putString(KEY, events.rows.toString()).commit()
    }

    fun peek(c: Context, token: String? = Prefs.token(c)): JSONArray = synchronized(Prefs.sessionLock) {
        if (token == null || token != Prefs.token(c)) JSONArray()
        else load(c)?.pending(owner(token)) ?: JSONArray()
    }

    fun stop(c: Context, token: String, entry: JSONObject) =
        update(c, token) { it.stop(owner(token), entry) }

    fun reviews(c: Context, token: String): JSONArray = synchronized(Prefs.sessionLock) {
        if (token.isBlank() || token != Prefs.token(c)) JSONArray()
        else load(c)?.reviews(owner(token)) ?: JSONArray()
    }

    fun confirmReview(c: Context, token: String, entry: JSONObject, proof: JSONObject) =
        finish(c, token, entry) { it.confirmReview(owner(token), entry, proof) }

    fun rejectGps(c: Context, token: String, entry: JSONObject, reason: String) =
        update(c, token) { it.rejectGps(owner(token), entry, reason) }

    fun recapture(c: Context, token: String, rejected: JSONObject, replacement: JSONObject) =
        update(c, token) { it.recapture(owner(token), rejected, replacement, System.currentTimeMillis()) }

    // Keep paused events visible to /me reconciliation and the rider, but
    // exclude them from both network retries and WorkManager back-off.
    fun retryable(c: Context, token: String): JSONArray = synchronized(Prefs.sessionLock) {
        if (token != Prefs.token(c)) JSONArray()
        else load(c)?.retryable(owner(token)) ?: JSONArray()
    }

    fun remove(c: Context, token: String, entry: JSONObject) =
        finish(c, token, entry) { it.acknowledge(owner(token), entry) }

    private fun finish(c: Context, token: String, entry: JSONObject, confirm: (DeliveryEvents) -> Boolean) =
        synchronized(Prefs.sessionLock) {
            if (token != Prefs.token(c)) return@synchronized false
            val events = load(c) ?: return@synchronized false
            if (!confirm(events)) return@synchronized false
            val edit = sp(c).edit().putString(KEY, events.rows.toString())
            if (entry.has("offline_key") && dispatch(c, token)?.optString("key") == entry.optString("offline_key")) {
                edit.remove(slot(token))
                edit.putBoolean("completed-" + entry.optInt("txn_id"), true)
            }
            edit.commit()
        }

    fun completed(c: Context, id: Int) = sp(c).getBoolean("completed-" + id, false)

    fun size(c: Context): Int = peek(c).length()

    fun observed(c: Context, token: String): Set<String> {
        val pending = peek(c, token)
        return (0 until pending.length()).map { pending.getJSONObject(it).getString("client_event_id") }.toSet()
    }

    fun retainAssignments(c: Context, token: String, assignments: Set<String>, observed: Set<String>) =
        update(c, token) {
            val before = it.rows.toString()
            it.reconcile(owner(token), assignments, observed)
            before != it.rows.toString()
        }
}
