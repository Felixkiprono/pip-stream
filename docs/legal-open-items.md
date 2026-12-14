# Legal open items (internal)

The public legal pages (`web/src/screens/Legal.tsx`) leave these out rather than show blanks or invent them.
Fill them in, with legal review, before commercial launch, then bump the document versions in
`config/pipstream.php` (`legal_versions`) so customers are asked to accept the update.

| Item | Where it belongs |
|---|---|
| Legal entity name and registration number | Terms (intro), Software Licence (intro), Privacy (data controller) |
| Registered address | Terms, Software Licence, Privacy |
| Governing law and courts | Terms §14, Software Licence §11 |
| Data protection registration (e.g. Kenya ODPC) status | Privacy (intro) |
| Payment provider used at launch (Paystack is integrated but off) | Terms §8, Privacy §3 |
| Refund policy | Terms §8 |
| Complaint response timeframes | Terms §14 |
| Account deletion completion timeframe | Privacy §7 |
| Cookie consent record retention period | Privacy §4 |
| Cross-border transfer safeguards and processor agreements | Privacy §3 |
| Limitation of liability wording | Terms §10, Software Licence §9 |
| Regulatory position (no licence held; no exemption claimed) | What we do, Risk Disclosure §6, Terms intro |
| Executed-orders-per-month limits are shown on plans but not enforced by the engine yet | Pricing, Admin → Plans |
