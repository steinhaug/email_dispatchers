# E-postsystem v1.1 – spesifikasjon

Nov 19, 2026 · @Kim Steinhaug

## Endringer fra v1.0

v1.1 beholder transportreglene fra v1.0, men tetter tre hull: ingen beskyttelse mot volumeksplosjon, logging som ikke fanger krasj midt i sending, og en skjult fallback i utviklingsmodus.

- **Nytt:** Volumvern med dedupe, rate limits og circuit breaker (seksjon 4). Direkte svar på hendelsen med 180 000 mailer.
- **Nytt:** Loggraden skrives *før* sendeforsøket (status `pending`), slik at krasj og timeouts blir synlige.
- **Nytt:** Feilkodene `INVALID_RECIPIENT`, `RECIPIENT_SUPPRESSED`, `TRANSPORT_UNAVAILABLE`, `PROVIDER_RATE_LIMITED`, `RATE_LIMITED`, `DUPLICATE`, `MAIL_HALTED` og `INTERNAL_ERROR`.
- **Endret:** Utviklingsmodus styres av `env => 'dev'`, ikke av at transport mangler.
- **Endret:** `email_broadcast()` er en stub i v1 som alltid returnerer `BROADCAST_UNAVAILABLE`, til markedsføringsmodulen er spesifisert.
- **Avklart:** Logg lagres i database, ikke fil. Returformatet er definert (seksjon 3).
- **Avklart:** Én mottaker per kall i v1. CC/BCC støttes ikke.

## 1. Mål og prinsipper

Én mailmodul for Easy Webshop, Easy CMS og øvrige løsninger, med forutsigbar transport, sporbar logg og synlige feil.

1. **Ingen runtime-fallback.** Transport velges ut fra konfigurasjon *før* sending, aldri fordi et forsøk feilet.
2. **Ingen PHP `mail()`, sendmail eller qmail.**
3. **Sendt = akseptert av transportør.** Levering er en egen status som kommer via webhooks i v1.1.
4. **Logg før send.** Hvert forsøk får en loggrad før transporten kalles.
5. **Systemet stopper seg selv** før en feil koster penger (volumvern).
6. **Modulen kaster aldri unntak til kaller.** Alle feil returneres som resultatobjekt.
7. **Feil skal være synlige, forståelige og mulige å rette.**

## 2. Konfigurasjon og transportvalg

Hver funksjon har én tillatt transport per konfigurasjon. Matrisen under er låst.

| Funksjon | Kun SMTP | Kun Postmark | Begge | Ingen |
| --- | --- | --- | --- | --- |
| `email_dispatch()` | SMTP | `CONFIG_MISSING` | SMTP | `CONFIG_MISSING` |
| `email_transactional()` | SMTP | Postmark (transactional stream) | Postmark (transactional stream) | `CONFIG_MISSING` |
| `email_broadcast()` | `BROADCAST_UNAVAILABLE` | `BROADCAST_UNAVAILABLE` i v1 | `BROADCAST_UNAVAILABLE` i v1 | `BROADCAST_UNAVAILABLE` |

**«Konfigurert» betyr at alle påkrevde felt finnes og ikke er tomme.** Gyldigheten sjekkes ikke ved routing. Feil Postmark-token gir `AUTH_FAILED` og *ingen* SMTP-forsøk, selv om SMTP er konfigurert.

At `email_transactional()` går via SMTP når Postmark mangler, er et konfigurasjonsvalg og ikke en fallback. Valgt transport logges på hver rad og vises som statuslinje i admin.

```php
$mail_conf = [
    'env'        => 'production',          // 'production' | 'dev'
    'from_email' => 'post@butikk.no',
    'from_name'  => 'Butikk AS',
    'smtp' => [
        'host'       => 'smtp.example.no',
        'port'       => 587,
        'encryption' => 'tls',             // 'tls' | 'ssl'
        'username'   => '...',
        'password'   => '...',
        'timeout'    => 10,                // sekunder
    ],
    'postmark' => [
        'server_token'         => '...',   // én Postmark-server per kunde
        'stream_transactional' => 'outbound',
        'stream_internal'      => null,    // valgfri, for varsler til butikkeier
        'stream_broadcast'     => null,    // ubrukt i v1
        'timeout'              => 10,
    ],
    'limits'  => [ /* se seksjon 4 */ ],
    'dev_dir' => '/var/mail-dev/',         // utenfor webroot
];
```

**Implementasjonsregler**

- SMTP sendes via PHPMailer (Composer) med eksplisitt `Timeout`. `SMTPDebug` skal aldri skrive til output. Fang den via `Debugoutput`-closure og vask den før logging.
- Postmark sendes via HTTP API (`POST /email` med feltet `MessageStream`), ikke via Postmarks SMTP. HTTP API gir strukturerte feilkoder og `MessageID` i responsen.
- `from_email` må være verifisert sender eller domene i Postmark. Admin får en «Send testmail»-knapp ved lagring av innstillinger.
- Interne varsler til butikkeier sendes via `email_transactional()` med `category => 'internal'`. De rutes til `stream_internal` hvis den er satt, ellers til `stream_transactional`.

## 3. Offentlig API, sendeflyt og returformat

Eksisterende parameterrekkefølge beholdes. Ny siste parameter er `array $opt = []`.

| Nøkkel i `$opt` | Type | Formål |
| --- | --- | --- |
| `template` | string | Malnavn, f.eks. `order_confirmation`. Logges i stedet for innhold. Påkrevd. |
| `ref_type`, `ref_id` | string | Kobling til forretningsobjekt, f.eks. `order` / `1234`. |
| `dedupe_key` | string | Overstyrer standardnøkkelen (seksjon 4). |
| `force_resend` | bool | Hopper over dedupe. Brukes kun av «Send på nytt» i admin. |
| `user_triggered` | bool | Aktiverer IP-grense (kontaktskjema, GDPR-token, glemt passord). |
| `category` | string | `transactional` (standard) eller `internal`. Kun for `email_transactional()`. |
| `reply_to`, `attachments`, `headers` | – | Som i dag. |

**Sendeflyt.** Rekkefølgen er fast. Første brudd avslutter flyten.

1. Valider mottaker: `filter_var(FILTER_VALIDATE_EMAIL)` og ingen CR/LF i adresser eller emne. Brudd gir `INVALID_RECIPIENT`.
2. Velg transport etter matrisen i seksjon 2. Mangler den, gir det `CONFIG_MISSING` eller `BROADCAST_UNAVAILABLE`.
3. Sjekk circuit breaker, dedupe og rate limits (seksjon 4).
4. Sett inn loggrad med status `pending`.
5. Kall transport.
6. Oppdater loggraden med resultat, `provider_message_id` og varighet.
7. Ved feil: opprett eller oppdater admin-varsel (aggregert, seksjon 7).

Også blokkerte kall (trinn 1–3) får en loggrad, med status `blocked`.

**Kallregel:** Mail sendes etter at ordren er committet i databasen, aldri inne i en transaksjon.

**Returformat.** Bruk value object `MailResult` med readonly-properties (PHP 8.1+), eller en assosiativ array med samme nøkler på eldre PHP.

```php
[
    'ok'                  => bool,     // true kun ved status 'accepted' eller 'stored'
    'status'              => 'accepted'|'failed'|'unknown'|'blocked'|'stored',
    'code'                => ?string,  // feilkode fra seksjon 6, null ved ok
    'ref'                 => 'MAIL-1042',
    'log_id'              => 1042,
    'transport'           => 'smtp'|'postmark'|'eml'|null,
    'provider_message_id' => ?string,
    'detail'              => ?string,  // teknisk, kun logg/utvikler
]
```

**Kompatibilitetslag:** En wrapper returnerer `null` ved ok og feilstreng ellers. Den merkes `@deprecated`.

## 4. Volumvern og misbruksvern

Volumvernet skal stoppe en løkke etter noen hundre mailer, ikke etter 180 000. Det er seksjonen med størst økonomisk verdi.

Grensene leses fra `$mail_conf['limits']`. Alle tellinger gjøres mot `mail_log`.

| Grense | Standard | Ved brudd |
| --- | --- | --- |
| Dedupe, ref-bundet mail (`template` + `ref_type` + `ref_id` + mottaker) | Maks én `accepted` noensinne | `DUPLICATE`, ikke sendt |
| Dedupe, mail uten ref (`template` + mottaker) | 1 per 5 min | `DUPLICATE`, ikke sendt |
| Per mottaker, alle maler | 20 per time | `RATE_LIMITED` |
| Per IP, kun `user_triggered` | 5 per time | `RATE_LIMITED` |
| Circuit breaker, hele installasjonen | 300 per time / 2000 per døgn | `MAIL_HALTED`. All sending stopper til admin reaktiverer manuelt. |

- Circuit breaker-grensene settes til ca. 10 ganger normalt volum per kunde. Standardverdiene er bare et utgangspunkt.
- **Bevisst avveining:** Breakeren stopper også ordrebekreftelser. Det er bedre at 50 ordrebekreftelser blir liggende enn at en løkke fakturerer 180 000 mailer.
- Dedupe på ref-bundne mailer gjør ordrebekreftelser idempotente. Dobbel innsending eller refresh av kvitteringssiden sender ikke på nytt.
- Brukerutløste mailer (kontaktskjema, GDPR-token) skal aldri gjengi fritekst fra brukeren. Captcha eller honeypot ligger i skjemaet, ikke i mailmodulen.
- `origin` logges automatisk: `cli` med skriptnavn når mailen kommer fra cron, `web` med IP ellers. Det er slik neste løkke spores til kilden.

**Indeks-krav:** Tellingene må gå på indeks (seksjon 5). En tellespørring skal ta under 5 ms.

## 5. Logging

All sending logges i tabellen `mail_log` i databasen. Innhold og emne logges ikke. Malnavn og ref gir sporbarheten.

| Kolonne | Type | Merknad |
| --- | --- | --- |
| `id` | BIGINT PK | Referanse vises som `MAIL-{id}` |
| `created_at`, `updated_at` | DATETIME(3) |  |
| `function` | ENUM `dispatch`, `transactional`, `broadcast` |  |
| `category` | ENUM `transactional`, `internal` |  |
| `transport` | ENUM `smtp`, `postmark`, `eml`, `none` | `none` ved blokkering før transportvalg |
| `stream` | VARCHAR(64) NULL | Postmark message stream |
| `template` | VARCHAR(64) |  |
| `ref_type`, `ref_id` | VARCHAR(32), VARCHAR(64) NULL |  |
| `recipient` | VARCHAR(254) NULL | Nulles ved anonymisering |
| `recipient_hash` | CHAR(64) | `sha256(lowercase(trim(email)))`. Brukes til telling etter anonymisering. |
| `status` | ENUM `pending`, `accepted`, `failed`, `unknown`, `blocked`, `stored` | `delivered` og `bounced` kommer i v1.1 |
| `error_code` | VARCHAR(32) NULL | Fra seksjon 6 |
| `error_detail` | TEXT NULL | Vasket. Aldri passord, token eller AUTH-linjer. |
| `provider_message_id` | VARCHAR(64) NULL | Postmark `MessageID` eller SMTP Message-ID |
| `origin` | ENUM `web`, `cli` |  |
| `origin_ip` | VARBINARY(16) NULL |  |
| `origin_script` | VARCHAR(255) NULL |  |
| `duration_ms` | INT NULL |  |
| `resend_of` | BIGINT NULL | Peker til originalen ved manuell resending |

**Indekser:** `(recipient_hash, created_at)`, `(template, ref_type, ref_id, status)`, `(status, created_at)`, `(origin_ip, created_at)`, `(created_at)`.

**Logg før send.** Raden settes inn som `pending` før transporten kalles. En rad som står som `pending` i over 10 minutter betyr at prosessen døde midt i sending. Den vises som `unknown` / `SEND_UNKNOWN` i admin, uten automatisk retry.

**Retensjon (GDPR).** Etter 90 dager settes `recipient` og `origin_ip` til NULL. Raden slettes etter 24 måneder. Begge verdiene er konfigurerbare og kjøres av et daglig cron-skript. Behandlingen føres i personvernerklæringen.

## 6. Feilkoder og mapping

Tretten interne koder dekker alle utfall. Ingen av dem utløser automatisk retry i v1. «Send på nytt» i admin gjør manuell resending mulig ved `failed` og `unknown`.

| Kode | Betydning | Status | Adminhåndtering |
| --- | --- | --- | --- |
| `CONFIG_MISSING` | Ingen tillatt transport for funksjonen | blocked | Vedvarende varsel |
| `BROADCAST_UNAVAILABLE` | Broadcast ikke tilgjengelig | blocked | Nyhetsbrev-UI skjult eller sperret |
| `AUTH_FAILED` | SMTP-innlogging eller Postmark-token avvist | failed | Vedvarende varsel |
| `MAIL_HALTED` | Circuit breaker utløst | blocked | Vedvarende varsel og manuell reaktivering |
| `TRANSPORT_UNAVAILABLE` | Fikk ikke kontakt, eller leverandør nede | failed | Aggregert varsel |
| `SEND_FAILED` | Transportør avviste meldingen | failed | Aggregert varsel |
| `SEND_UNKNOWN` | Timeout etter at forespørselen var sendt, eller `pending` for lenge | unknown | Aggregert varsel med resend-knapp |
| `PROVIDER_RATE_LIMITED` | Postmark returnerte HTTP 429 | failed | Aggregert varsel |
| `INVALID_RECIPIENT` | Ugyldig adresse | blocked/failed | Kun historikk |
| `RECIPIENT_SUPPRESSED` | Mottaker er sperret hos Postmark (bounce, klage, avmelding) | failed | Kun historikk, med årsak |
| `RATE_LIMITED` | Eget volumvern | blocked | Varsel hvis over 10 per time |
| `DUPLICATE` | Dedupe | blocked | Kun logg |
| `INTERNAL_ERROR` | Unntak i modulen | failed | Aggregert varsel |

**Postmark → intern kode**

- Suksess krever `ErrorCode === 0` og en `MessageID` i responsen. Sjekk alltid `ErrorCode` i responskroppen, ikke bare HTTP-status.
- HTTP 401 / `ErrorCode` 10 → `AUTH_FAILED`
- `ErrorCode` 406 (inactive recipient) → `RECIPIENT_SUPPRESSED`
- `ErrorCode` 300 → `SEND_FAILED`. Mottakere er allerede validert lokalt, så 300 betyr som regel feil i From-adresse eller payload, altså en konfigurasjonsfeil.
- HTTP 429 → `PROVIDER_RATE_LIMITED`
- HTTP 500/503 / `ErrorCode` 100 → `TRANSPORT_UNAVAILABLE`
- cURL fikk ikke kobling (`CURLE_COULDNT_CONNECT`, DNS) → `TRANSPORT_UNAVAILABLE`
- cURL timeout etter at koblingen var oppe → `SEND_UNKNOWN`
- Øvrige 422-koder → `SEND_FAILED`

**SMTP (PHPMailer) → intern kode**

- Kobling eller TLS feiler → `TRANSPORT_UNAVAILABLE`
- AUTH avvist (535) → `AUTH_FAILED`
- RCPT 550 5.1.1 og lignende → `INVALID_RECIPIENT`
- Annen 4xx/5xx → `SEND_FAILED`
- Timeout etter DATA → `SEND_UNKNOWN`

Verifiser Postmark-kodene mot [API-dokumentasjonen](https://postmarkapp.com/developer/api/overview) under implementering.

## 7. Feilvisning

Admin får handlingsrettet status uten rå tekniske feil. Sluttbruker får bare konsekvensen. Mailfeil varsles **aldri** på e-post.

**Admin**

- **Statuslinje** i innstillinger og dashboard, for eksempel: «Ordrebekreftelser sendes via Postmark. Generell e-post via SMTP. Nyhetsbrev: ikke tilgjengelig.»
- **Vedvarende varsel** ved `CONFIG_MISSING`, `AUTH_FAILED` og `MAIL_HALTED`. Varselet står til konfigurasjonen er endret og neste sending lykkes, eller til admin reaktiverer.
- **Aggregerte varsler** for øvrige feil, for eksempel «3 e-poster feilet siste time» med lenke til historikk. Maks ett varsel per kode per time.
- **Historikk:** filter på status, mal og ref. Kolonner: referanse, tid, mal, mottaker, status og lesbar årsak. Teknisk detalj ligger bak en utvid-knapp.
- **Ordrevisning:** Mailstatus for ordren hentes via `ref_type`/`ref_id`, med knappen «Send på nytt» ved `failed` eller `unknown`.

| Kode | Tekst til admin |
| --- | --- |
| `AUTH_FAILED` | Innloggingen til e-posttjenesten ble avvist. Kontroller brukernavn/passord eller API-nøkkel. |
| `CONFIG_MISSING` | E-post er ikke satt opp. Ingen e-post sendes før innstillingene er fylt ut. |
| `MAIL_HALTED` | Utsendelse er stoppet fordi uvanlig mange e-poster ble sendt på kort tid. Kontroller historikken før du aktiverer igjen. |
| `SEND_UNKNOWN` | Vi fikk ikke bekreftet om e-posten ble sendt. Sjekk med mottaker før du sender på nytt. |
| `RECIPIENT_SUPPRESSED` | Mottakeradressen er sperret etter tidligere avvisning eller avmelding. |

**Sluttbruker**

- **Checkout:** Ved `failed`, `unknown` eller `blocked` (unntatt `DUPLICATE`) vises: «Bestillingen er registrert. Vi kunne dessverre ikke sende ordrebekreftelsen på e-post.» En mailfeil presenteres aldri som mislykket bestilling.
- **GDPR-portal og glemt passord:** Samme melding vises uansett utfall: «Hvis adressen er registrert, får du en e-post med lenke.» Det hindrer oppslag av hvilke adresser som finnes.
- **`RATE_LIMITED`:** «For mange forsøk. Prøv igjen senere.» Ingen detaljer om grensene.

## 8. Utviklingsmodus

Utviklingsmodus styres av `env => 'dev'`, ikke av manglende transport. I v1.0 ville en glemt konfigurasjon i produksjon i stillhet skrevet `.eml`-filer i stedet for å feile. Det er en skjult fallback og bryter overordnet regel.

- `env = 'production'` uten transport gir `CONFIG_MISSING`. Ingen filer skrives.
- I `env = 'dev'` skriver alle tre funksjoner ferdig generert melding som `.eml` til `dev_dir` (utenfor webroot), med status `stored` og transport `eml`. Ingen faktisk utsendelse.
- Volumvern, dedupe og logging er aktive i dev, slik at de kan testes.
- `email_broadcast()` følger samme regel og returnerer `BROADCAST_UNAVAILABLE` også i dev i v1.

## 9. email\_broadcast() og utenfor scope

`email_broadcast()` implementeres i v1 som stub: signaturen finnes, kallet logges og returnerer alltid `BROADCAST_UNAVAILABLE`. Markedsføring spesifiseres som egen modul når transaksjonsdelen er i drift.

Krav som den modulen må dekke, notert her så de ikke glemmes:

- Lokalt samtykkeflagg sjekkes før hver mottaker (markedsføringsloven § 15).
- Postmark broadcast stream med avmeldingshåndtering aktivert. Avmeldinger synkroniseres tilbake til lokalt flagg.
- Utsendelse via batch-endepunkt fra cron, aldri fra web-request. Hver mottaker får egen loggrad.
- Egen kvote, adskilt fra circuit breaker for transaksjonsmail.

**Utenfor v1, planlagt i v1.1**

1. Postmark-webhooks for Bounce og SpamComplaint, som oppdaterer status til `bounced` og varsler admin. Prioriteres først, siden Postmark har tatt kontakt om feilsendinger tidligere.
2. Delivery-webhook, som gir status `delivered`.
3. Kø med asynkron worker, hvis synkron sending viser seg å forsinke checkout.
4. Dev-redirect: alle mailer til én testadresse via ekte transport.

## 10. Akseptansekriterier

Implementasjonen er ferdig når alle punktene under er verifisert med automatiserte tester eller dokumentert manuell test.

- [ ] Kun SMTP: `dispatch` og `transactional` sendes via SMTP. `broadcast` gir `BROADCAST_UNAVAILABLE`.
- [ ] Kun Postmark: `transactional` sendes via Postmark. `dispatch` gir `CONFIG_MISSING`.
- [ ] Begge konfigurert, feil Postmark-token: `transactional` gir `AUTH_FAILED`, og loggen viser null SMTP-forsøk. **Dette er kjernetesten for at fallback ikke finnes.**
- [ ] Ordrebekreftelse for samme ordre sendes to ganger: andre kall gir `DUPLICATE`. Med `force_resend` sendes den, og raden har `resend_of`.
- [ ] Løkke i CLI med 1000 kall: sending stopper ved breakergrensen, `MAIL_HALTED` vises i admin, og antall `accepted` er maks lik grensen.
- [ ] Prosessen drepes etter at `pending`-raden er skrevet: raden vises som `SEND_UNKNOWN` etter 10 minutter.
- [ ] Mailfeil i checkout: ordren er lagret, og kunden ser riktig melding.
- [ ] Kontaktskjema sendt 10 ganger fra samme IP innen en time: kall 6–10 gir `RATE_LIMITED`.
- [ ] `env = 'production'` uten transport: ingen `.eml`-filer skrives.
- [ ] Søk i `mail_log` og applikasjonslogger etter passord, token og meldingsinnhold gir null treff.
- [ ] Header injection: mottaker eller emne med CR/LF gir `INVALID_RECIPIENT`, og ingenting sendes.
- [ ] Postmark-respons med HTTP 200 og `ErrorCode` ulik 0 blir behandlet som feil.
