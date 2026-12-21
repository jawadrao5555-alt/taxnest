package pk.taxnest.rider

import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.*
import org.junit.Test
import java.util.UUID

class DeliveryGpsRecoveryTest {
    private val now = 1_800_000_000_000L

    private fun event(at: Long = now) = JSONObject()
        .put("txn_id", 10).put("assignment_revision", "r1")
        .put("client_event_id", UUID.randomUUID().toString())
        .put("place_type", "home").put("place_label", "Front gate")
        .put("received_amount", "0").put("captured_at", at)
        .put("lat", 31.52).put("lng", 74.35).put("accuracy_m", 12)

    @Test fun onlyDefinitiveGpsRejectionsPauseTheMatchingEventAcrossRestart() {
        assertNull(DeliveryEvents.gpsRejection(422, null))
        val fields = JSONObject().put("accuracy_m", JSONArray().put("Out of range"))
        assertEquals("inaccurate_gps", DeliveryEvents.gpsRejection(422, JSONObject().put("errors", fields)))
        fields.put("received_amount", JSONArray().put("Invalid amount"))
        assertNull(DeliveryEvents.gpsRejection(422, JSONObject().put("errors", fields)))
        assertNull(DeliveryEvents.gpsRejection(409, JSONObject().put("error", "gps_not_synced")))
        assertNull(DeliveryEvents.gpsRejection(422, JSONObject().put("error", "invalid_amount")))
        for (reason in listOf("stale_gps", "bad_gps_time", "inaccurate_gps", "gps_mismatch", "too_far")) {
            val body = JSONObject().put("error", reason)
            assertEquals(reason, DeliveryEvents.gpsRejection(422, body))
            assertNull(DeliveryEvents.gpsRejection(503, body))
            val events = DeliveryEvents(JSONArray())
            val first = event()
            assertTrue(events.insert("11", first))
            assertTrue(events.insert("11", event().put("txn_id", 20)))
            assertFalse(events.rejectGps("22", first, reason))
            assertFalse(events.rejectGps("11", first, "gps_not_synced"))
            assertFalse(events.rejectGps("11", first, "assignment_changed"))
            assertEquals(2, events.retryable("11").length())
            assertTrue(events.rejectGps("11", first, reason))
            val restored = DeliveryEvents(JSONArray(events.rows.toString()))
            assertEquals(2, restored.pending("11").length())
            assertEquals(reason, restored.pending("11").getJSONObject(0).getString("gps_rejection"))
            assertEquals(1, restored.retryable("11").length())
            assertEquals(20, restored.retryable("11").getJSONObject(0).getInt("txn_id"))
            assertTrue(restored.acknowledge("11", first))
            assertEquals(1, restored.pending("11").length())
        }
    }

    @Test fun freshGpsCannotAddCashToPrepaidOrDropAnExistingCollection() {
        for (amount in listOf(null, "1260.50")) {
            val events = DeliveryEvents(JSONArray())
            val first = event(now - 601_000).apply {
                if (amount == null) remove("received_amount") else put("received_amount", amount)
            }
            assertTrue(events.insert("11", first))
            assertTrue(events.rejectGps("11", first, "stale_gps"))
            val rejected = events.pending("11").getJSONObject(0)
            val replacement = event()
            if (amount != null) replacement.remove("received_amount")
            assertFalse(events.recapture("11", rejected, replacement, now))
            if (amount == null) replacement.remove("received_amount") else replacement.put("received_amount", amount)
            assertTrue(events.recapture("11", rejected, replacement, now))
            val saved = DeliveryEvents(JSONArray(events.rows.toString())).retryable("11").getJSONObject(0)
            assertEquals(amount != null, saved.has("received_amount"))
            assertEquals(amount, saved.opt("received_amount"))
        }
    }

    @Test fun recaptureCannotReplaceAnUnconfirmedPaymentOrChangeEvidenceOutsideGps() {
        val events = DeliveryEvents(JSONArray())
        val first = event(now - 30_000)
        assertTrue(events.insert("11", first))
        assertFalse(events.recapture("11", first, event(), now))
        assertTrue(events.rejectGps("11", first, "gps_mismatch"))
        val rejected = events.pending("11").getJSONObject(0)
        assertFalse(events.recapture("22", rejected, event(), now))
        for (invalid in listOf(
            event().put("client_event_id", first.getString("client_event_id")),
            event().put("txn_id", 20), event().put("assignment_revision", "r2"),
            event().put("received_amount", "1260.50"), event().put("place_type", "business"),
            event().put("place_label", "Different gate"), event().put("accuracy_m", 151),
            event(now - 30_000), event(now + 1)
        )) assertFalse(events.recapture("11", rejected, invalid, now))
        assertEquals(0, events.retryable("11").length())
        assertEquals("0", events.pending("11").getJSONObject(0).getString("received_amount"))
    }

    @Test fun freshFixPreservesCreditAndIgnoresDelayedRepliesForTheOldEvent() {
        val events = DeliveryEvents(JSONArray())
        val first = event(now - 601_000)
        assertTrue(events.insert("11", first))
        assertTrue(events.rejectGps("11", first, "stale_gps"))
        val rejected = events.pending("11").getJSONObject(0)
        assertFalse(events.recapture("11", rejected, event(now - 120_001), now))
        val replacement = event(now - 5_000)
        assertTrue(events.recapture("11", rejected, replacement, now))
        assertFalse(events.rejectGps("11", first, "stale_gps"))
        assertFalse(events.acknowledge("11", first))
        assertFalse(events.recapture("11", rejected, event(), now))
        events.reconcile("11", emptySet(), setOf(first.getString("client_event_id")))
        val current = events.retryable("11").getJSONObject(0)
        assertEquals(replacement.getString("client_event_id"), current.getString("client_event_id"))
        assertEquals("0", current.getString("received_amount"))
        assertTrue(events.acknowledge("11", replacement))
        assertEquals(0, events.pending("11").length())
    }
}
