package pk.taxnest.rider

import org.json.JSONArray
import org.json.JSONObject

/** Rider primary keys are global. The API binds each rider to its company. */
internal class DeliveryEvents(val rows: JSONArray) {
    private fun identity(e: JSONObject) = DeliveryAssignmentSafety.identity(
        e.optInt("txn_id").toString(), e.optString("assignment_revision")
    )
    private fun events() = (0 until rows.length()).mapNotNull { rows.optJSONObject(it) }
    private fun owned(e: JSONObject, rider: String) =
        rider.isNotBlank() && e.optString("queue_rider") == rider

    fun pending(rider: String): JSONArray = JSONArray(events().filter { owned(it, rider) })

    fun retryable(rider: String): JSONArray =
        JSONArray(events().filter { owned(it, rider) && !it.has("gps_rejection") })

    companion object {
        private val gpsErrors = setOf("stale_gps", "bad_gps_time", "inaccurate_gps", "gps_mismatch", "too_far")

        // Only a definitive rejection permits a fresh event. A 409 gps_not_synced,
        // timeout or ambiguous response must keep the original UUID and evidence.
        fun gpsRejection(code: Int, body: JSONObject?): String? {
            if (code != 422 || body == null) return null
            val reason = body.optString("error")
            if (reason in gpsErrors) return reason
            // Older queued fixes can fail field validation before the GPS checks.
            val fields = body.optJSONObject("errors") ?: return null
            if (fields.length() == 0) return null
            val keys = fields.keys()
            while (keys.hasNext()) {
                if (keys.next() !in setOf("lat", "lng", "accuracy_m", "captured_at")) return null
            }
            return "inaccurate_gps"
        }
    }

    fun insert(rider: String, entry: JSONObject): Boolean {
        val uuid = entry.optString("client_event_id")
        if (rider.isBlank() || uuid.isBlank() || entry.optInt("txn_id") <= 0 ||
            entry.optString("assignment_revision").isBlank()) return false
        for (old in events()) {
            if (old.has("queue_rider") && !owned(old, rider)) continue
            // Keep the first captured amount, GPS evidence and event UUID.
            if (identity(old) == identity(entry) || old.optString("client_event_id") == uuid) return false
        }
        rows.put(JSONObject(entry.toString()).put("queue_rider", rider))
        return true
    }

    private fun indexOf(rider: String, entry: JSONObject): Int? {
        val uuid = entry.optString("client_event_id")
        if (uuid.isBlank()) return null
        return (0 until rows.length()).firstOrNull { i ->
            val old = rows.optJSONObject(i) ?: return@firstOrNull false
            owned(old, rider) && identity(old) == identity(entry) && old.optString("client_event_id") == uuid
        }
    }

    fun acknowledge(rider: String, entry: JSONObject): Boolean {
        val index = indexOf(rider, entry) ?: return false
        rows.remove(index)
        return true
    }

    fun rejectGps(rider: String, entry: JSONObject, reason: String): Boolean {
        if (reason !in gpsErrors) return false
        val index = indexOf(rider, entry) ?: return false
        rows.getJSONObject(index).put("gps_rejection", reason)
        return true
    }

    // Compare and replace the rejected event in one write. Only the location
    // evidence and UUID may change. Never turn an earlier credit into cash.
    fun recapture(rider: String, rejected: JSONObject, replacement: JSONObject, nowMs: Long): Boolean {
        val index = indexOf(rider, rejected) ?: return false
        val old = rows.getJSONObject(index)
        if (old.optString("gps_rejection") !in gpsErrors || identity(old) != identity(replacement)) return false
        val uuid = replacement.optString("client_event_id")
        if (uuid.isBlank() || events().any { it.optString("client_event_id") == uuid }) return false
        for (field in listOf("place_type", "place_label", "received_amount")) {
            if (old.opt(field) != replacement.opt(field)) return false
        }
        val at = replacement.optLong("captured_at")
        val previous = old.optLong("captured_at")
        if (at <= 0L || nowMs - at !in 0L..120_000L || at == previous ||
            (previous <= nowMs && at < previous)) return false
        if (replacement.optDouble("lat") !in 22.8..37.5 ||
            replacement.optDouble("lng") !in 60.4..77.6 ||
            replacement.optDouble("accuracy_m") !in 0.0..150.0) return false

        val fresh = JSONObject(old.toString())
        fresh.remove("gps_rejection")
        for (field in listOf("client_event_id", "captured_at", "lat", "lng", "accuracy_m")) {
            fresh.put(field, replacement.get(field))
        }
        rows.put(index, fresh)
        return true
    }

    fun reconcile(rider: String, assignments: Set<String>, observed: Set<String>) {
        for (i in rows.length() - 1 downTo 0) {
            val e = rows.optJSONObject(i) ?: continue
            // Upgrade only an exact assignment confirmed by this authenticated /me.
            if (!e.has("queue_rider") && e.optString("assignment_revision").isNotBlank() &&
                identity(e) in assignments) e.put("queue_rider", rider)
            if (owned(e, rider) && e.optString("client_event_id") in observed &&
                identity(e) !in assignments) rows.remove(i)
        }
    }
}
