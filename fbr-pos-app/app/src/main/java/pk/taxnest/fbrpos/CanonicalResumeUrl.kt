package pk.taxnest.fbrpos

import java.net.URI

/** Reopen only this app's canonical HTTPS document after Android restores a WebView. */
internal object CanonicalResumeUrl {
    fun select(savedUrl: String?, host: String, startUrl: String): String =
        if (isCanonical(savedUrl, host)) savedUrl!! else startUrl

    fun isCanonical(savedUrl: String?, host: String): Boolean {
        if (savedUrl.isNullOrBlank()) return false
        return try {
            val uri = URI(savedUrl)
            if (!uri.isOpaque && uri.scheme.equals("https", ignoreCase = true) &&
                uri.host.equals(host, ignoreCase = true) && uri.userInfo == null &&
                (uri.port == -1 || uri.port == 443)
            )
        } catch (_: Exception) {
            false
        }
    }
}
