package pk.taxnest.rider

import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.*
import org.junit.Test

class DeliveryEventsTest {
    private fun event(id: String, rev: String, amount: String) = JSONObject()
        .put("client_event_id", id).put("assignment_revision", rev)
        .put("received_amount", amount).put("txn_id", 10)

    @Test fun reconnectKeepsOriginalAmountAndIgnoresStaleResponses() {
        val first = event("first", "r1", "500")
        val events = DeliveryEvents(JSONArray())
        assertTrue(events.insert("11", first))
        assertFalse(events.insert("11", first))
        assertFalse(events.insert("11", event("other", "r1", "0")))
        assertTrue(events.insert("22", event("tenant2", "r1", "0")))
        val restored = DeliveryEvents(JSONArray(events.rows.toString()))
        assertEquals("500", restored.pending("11").getJSONObject(0).getString("received_amount"))
        assertEquals(1, restored.pending("22").length())
        assertFalse(restored.acknowledge("22", first))
        val second = event("second", "r2", "0")
        assertFalse(restored.insert("11", second))
        // Earlier versions could already hold both revisions. Preserve the
        // original stale-ACK assertions against that exact serialized state.
        val oldQueue = DeliveryEvents(JSONArray())
        assertTrue(oldQueue.insert("11", second))
        restored.rows.put(oldQueue.rows.getJSONObject(0))
        restored.reconcile("11", emptySet(), setOf("first"))
        assertFalse(restored.acknowledge("11", first))
        assertFalse(restored.acknowledge("11", event("second", "r1", "0")))
        assertEquals("second", restored.pending("11").getJSONObject(0).getString("client_event_id"))
        assertTrue(restored.acknowledge("11", second))
        assertFalse(restored.acknowledge("11", second))
        assertEquals(1, restored.pending("22").length())
    }

    @Test fun newlyPublishedAssignmentCannotCollectAgainWhileOriginalAckIsOutstanding() {
        for (amount in listOf("0", "500")) {
            val original = event("first", "old", amount)
            val queue = DeliveryEvents(JSONArray())
            // A /me request starts before the cash decision reaches disk.
            val observed = emptySet<String>()
            assertTrue(queue.insert("11", original))
            queue.reconcile("11", setOf("10:new"), observed)
            val restored = DeliveryEvents(JSONArray(queue.rows.toString()))
            assertFalse(restored.insert("11", event("second", "new", "500")))
            assertEquals(1, restored.retryable("11").length())
            assertEquals(amount, restored.pending("11").getJSONObject(0).getString("received_amount"))
            assertTrue(restored.insert("11", event("different", "new", "500").put("txn_id", 12)))
            restored.reconcile("11", setOf("10:new"), setOf("first"))
            assertEquals(1, restored.reviews("11").length())
            assertEquals(1, restored.pending("11").length())
            assertFalse(restored.acknowledge("11", original))
            assertFalse(restored.insert("11", event("second", "new", "500")))
        }
    }

    @Test fun absentAssignmentDoesNotEraseCashOrCreditOrAuthorizeAnotherCollection() {
        for (amount in listOf("500", "0")) {
            val original = event("first", "r1", amount)
            val events = DeliveryEvents(JSONArray())
            assertTrue(events.insert("11", original))
            events.reconcile("11", emptySet(), setOf("first"))
            val restored = DeliveryEvents(JSONArray(events.rows.toString()))
            assertEquals(0, restored.retryable("11").length())
            assertEquals(0, restored.reviews("22").length())
            assertEquals(amount, restored.reviews("11").getJSONObject(0).getString("received_amount"))
            assertFalse(restored.insert("11", event("second", "r2", amount)))
            assertFalse(restored.acknowledge("11", original))
            val proof = JSONObject().put("client_event_id", "first").put("recorded", true)
            assertFalse(restored.confirmReview("22", original, proof))
            assertFalse(restored.confirmReview("11", event("first", "r1", "1"), proof))
            assertFalse(restored.confirmReview("11", original, JSONObject().put("recorded", true)))
            assertTrue(restored.confirmReview("11", original, proof))
            assertFalse(restored.confirmReview("11", original, proof))
            assertEquals(0, restored.reviews("11").length())
        }
    }

    @Test fun legacyEvidenceNeedsAnExactAssignmentBeforeUpload() {
        val old = DeliveryEvents(JSONArray().put(event("a", "rev", "500")))
        old.reconcile("wrong", setOf("10:next"), emptySet())
        assertEquals(0, old.pending("wrong").length())
        old.reconcile("11", setOf("10:rev"), emptySet())
        assertEquals(1, old.pending("11").length())
    }
}
