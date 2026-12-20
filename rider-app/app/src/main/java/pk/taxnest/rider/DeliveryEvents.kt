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

    fun acknowledge(rider: String, entry: JSONObject): Boolean {
        val uuid = entry.optString("client_event_id")
        if (uuid.isBlank()) return false
        for (i in 0 until rows.length()) {
            val old = rows.optJSONObject(i) ?: continue
            if (owned(old, rider) && identity(old) == identity(entry) && old.optString("client_event_id") == uuid) {
                rows.remove(i)
                return true
            }
        }
        return false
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
