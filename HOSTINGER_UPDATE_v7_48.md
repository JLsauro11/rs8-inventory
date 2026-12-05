# v7.48 — Match Current Stocks filter toolbar

Movement History uses the same shared rounded input, All movements dropdown, Clear filters link, and matching/authorized total record count as Current Stocks. User Action History follows the same pattern with All actions. The visible red Search button is removed; Enter and the existing delayed automatic search remain. A hidden submit preserves native form submission and a no-JavaScript fallback is available.

Corrects the prior malformed search label placement. Both toolbars retain server-side filtering, page-one resets, export parameters and authorized scope. Clear filters clears only the inline controls; custom date/product/bin/warehouse filters remain until cleared in the Custom Filter dialog. Counts are scoped to authorized rows; the extra total query runs only when a filter is active. No movement or database data is changed. Deploy latest main and hard-refresh; no migration required.
