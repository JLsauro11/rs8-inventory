# v7.54 — Compact cancelled movement display

Presentation-only refinement of v7.53. Original quantity, reversal amount and net stock effect appear in one wrapping inline row for a single original posting. The historical warehouse/bin balance appears directly below. The linked VOID reference and reversal posting date share a single compact line (exact timestamp in the tooltip). Grouped original movements retain an explicitly labelled all-time group summary; missing direct reversals do not claim a zero effect. Normal movements and all table/search/filter/export controls remain unchanged.

No stock postings, calculations, ledger rows, permissions, report query, exports or database schema are changed. Deploy main and refresh; stylesheet cache version is updated.
