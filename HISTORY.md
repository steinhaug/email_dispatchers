# Versjonshistorikk

## v1.0.0 – First Version

- `email_dispatch()` (SMTP), `email_transactional()` og `email_broadcast()` (Postmark, eller SMTP når Postmark ikke er satt opp), med felles parametere, vedlegg og `MailResult`.
- `email_routes_configure($mysqli, $mail_conf)` bruker vertens egen forbindelse, også `Mysqli2`, og oppretter tabellene selv med valgfritt `table_prefix`.
- Logg av hvert forsøk uten emne og innhold, med feilkode, feiltekst fra leverandøren og referanse `MAIL-123`.
- Volumvern: duplikatsperre, grenser per mottaker og IP, og en sikring som stopper all sending ved unormalt volum.
- Adminpanel med feil, varsler, sendelogg, testmail og reaktivering.
- Diskmodus (`env => 'dev'`) som skriver `.eml` i stedet for å sende.
- Egen standardavsender per Postmark-strøm.
