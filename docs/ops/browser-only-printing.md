# Browser-only receipt printing

The existing browser Print action remains the cloud-only path for PRA POS, FBR POS and Hotel. The TaxNest print extension bridges to Desktop Agent and is not an independent Windows printer driver. Do not advertise it as agentless silent printing.

On a managed Windows shop PC, Chrome or Edge 144+ can suppress the print dialog through the browser's `SilentPrintingEnabled` enterprise policy. The shop administrator controls that browser-wide policy. TaxNest must not install or change browser policy, assume that it is enabled, or route individual browser jobs to separate local printers. The browser uses its default printer and default paper settings. Keep the existing Desktop Agent flow for independently routed receipt, kitchen and counter printers. The browser Print button remains available without the policy, with a dialog.

Before using silent mode, set the printer queue to the matching 58 mm, 80 mm or A4 paper and print the synthetic sample from Printer Settings or Hotel Settings once. The sample only calls `window.print()` after a button click. It has no sale, fiscal number, print queue write or customer content. Check the physical roll: if the text prints once and a long blank length follows, compare the printer queue's default form/driver and the saved TaxNest paper setting, then try the sample again. A healthy spool result does not prove physical output. Do not reprint a fiscal invoice to diagnose blank feed.

This release adds guidance and a safe sample. It does not assert that New Chamba Guest House's driver or device is repaired; physical paper confirmation remains required. Rollback is a protected code release of these UI and GET-only route changes. No migration, company setting or stored print job is changed.

References: [Chrome SilentPrintingEnabled](https://chromeenterprise.google/policies/#SilentPrintingEnabled), [Edge SilentPrintingEnabled](https://learn.microsoft.com/deployedge/microsoft-edge-browser-policies/silentprintingenabled), and [Chrome printing extension API scope](https://developer.chrome.com/docs/extensions/reference/api/printing).
