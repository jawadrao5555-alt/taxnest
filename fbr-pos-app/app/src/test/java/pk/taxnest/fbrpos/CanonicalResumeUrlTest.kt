package pk.taxnest.fbrpos

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class CanonicalResumeUrlTest {
    private val start = "https://taxnest.pk/fbr-pos/login"

    @Test fun keepsCanonicalDeepLinkAndQuery() {
        val saved = "https://taxnest.pk/pos/orders/42?tab=recent#receipt"
        assertEquals(saved, CanonicalResumeUrl.select(saved, "taxnest.pk", start))
    }

    @Test fun discardsLegacyExternalAndDowngradedUrls() {
        for (saved in listOf(
            "https://taxnest.com.pk/pos/orders/42",
            "https://taxnest.pk.evil.example/pos/orders/42",
            "https://evil.example/pos/orders/42",
            "http://taxnest.pk/pos/orders/42",
            "https://user@taxnest.pk/pos/orders/42",
            "https://taxnest.pk:444/pos/orders/42",
            "invalid url"
        )) assertEquals(saved, start, CanonicalResumeUrl.select(saved, "taxnest.pk", start))
    }
    @Test fun restoredBackHistoryStaysOnCanonicalHost() {
        assertTrue(CanonicalResumeUrl.isCanonical("https://taxnest.pk/pos/orders/42", "taxnest.pk"))
        assertFalse(CanonicalResumeUrl.isCanonical("https://taxnest.com.pk/pos/orders/42", "taxnest.pk"))
        assertFalse(CanonicalResumeUrl.isCanonical("https://outside.example/", "taxnest.pk"))
    }

}
