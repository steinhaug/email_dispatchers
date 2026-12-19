# email_routes_hq v1.0: integrasjon i Din egen sang

Denne filen er skrevet for agenten som skal integrere biblioteket `steinhaug/email_routes_hq` i Din egen sang (`dinegensang.systemweb.no`). Les hele filen før du endrer kode. Prosjektets egne regler i `AGENTS.md` gjelder fortsatt. Der denne filen og `AGENTS.md` kolliderer, spør Kim.

Bibliotekets kildekode ligger på https://github.com/steinhaug/email_dispatchers. Endre aldri filene i `vendor/`. Feil i biblioteket rapporteres til Kim.

---

## 1. Hva biblioteket er

`email_routes_hq` erstatter all e-postsending i en PHP-applikasjon. Applikasjonen kaller én av tre globale funksjoner. Biblioteket velger transport, sender, logger hvert forsøk i MySQL og stopper sendinger som ser ut som en feil eller et misbruk.

Hva biblioteket gjør:

- **Velger transport automatisk.** Er Postmark konfigurert, går transaksjons-e-post og nyhetsbrev via Postmark. Er bare SMTP konfigurert, går alt via SMTP.
- **Logger alle forsøk uten innhold.** Emne og meldingstekst lagres aldri.
- **Gir hver feil et referansenummer** (`MAIL-123`) som både admin og logg viser.
- **Har volumvern.** Det stopper duplikater, for mange e-poster til én mottaker, for mange brukerutløste e-poster fra én IP, og en innebygd sikring stopper all utsendelse ved unormalt volum.
- **Har et adminpanel** som viser feil, varsler og sendelogg.
- **Sender ekte e-post også lokalt.** En lokal installasjon med Postmark-token sender akkurat som produksjon.
- **Har en diskmodus** (`env => 'dev'`) som skriver ekte MIME-meldinger (`.eml`) til disk i stedet for å sende. Den slås på bevisst, når man vil unngå utsending eller ikke har e-posttilgang.

**Regel for Din egen sang:** Prosjektet har Postmark og ikke SMTP. All e-post skal derfor gå via Postmark-rutene: `email_transactional()` for alt som utløses av en hendelse, og `email_broadcast()` bare for nyhetsbrev. Bruk ikke `email_dispatch()`. Den krever SMTP og returnerer `CONFIG_MISSING` i produksjon her. I diskmodus ser den ut til å virke, fordi alle tre funksjonene da skriver `.eml`. La deg ikke lure av det.

---

## 2. Oppgraderingsjobben

Målet er at hver e-post prosjektet sender, går gjennom biblioteket. Ingen kode skal lenger snakke direkte med Postmark.

### Hvor e-post sendes i dag

All e-post går allerede gjennom ett sted, så jobben er liten:

| Sted | Hva det gjør |
|---|---|
| `src/Mail.php` `Mail::raw()` | Sender via curl til `api.postmarkapp.com`, eller skriver `.html`/`.txt` til `MAIL_DIR` i dev. **Dette er det eneste stedet som faktisk sender.** |
| `src/Mail.php` `Mail::send()` | Henter malen i `templates/email/`, kaller `raw()` og logger i tabellen `emails`. |
| `src/bootstrap.php` `auth_send_mail()` | Auth-pakkens e-post, kaller `Mail::raw()`. |

Kallere av `Mail::send()` (sjekk at listen fortsatt stemmer med `grep -rn "Mail::send" src www bin`):

| Mal | Fil | Referanse |
|---|---|---|
| `ordrebekreftelse` | `src/Payment.php` | ordre |
| `tekstutkast` | `src/Lyrics.php` | ordre |
| `sang-klar` | `src/Admin.php` (levering) | ordre, kan sendes på nytt etter retting |
| `kansellert`, `refundert` | `src/Admin.php` via `Admin::mail()` | ordre |
| `retting-mottatt` | `src/Songs.php` | ordre, kan skje flere ganger |
| `innloggingslenke` | `src/Songs.php` | kunde, brukerutløst |
| auth-maler (passord, invitasjon, ny enhet) | `src/auth/lib/Auth.php` via `auth_send_mail()` | ingen, noen brukerutløste |

### Hva som skal endres

1. **`Mail::raw()`:** Erstatt curl-koden og `MAIL_DIR`-koden med ett kall til `email_transactional()`. Ta imot en valgfri `array $opt = []` og send den videre. Diskmodus håndteres nå av biblioteket (se del 5).
2. **`Mail::send()`:** Bygg `$opt` (mal, referanse, dedupe) og send den til `raw()`. Behold signaturen, så ingen kallere må endres.
3. **`auth_send_mail()`:** Beholdes og går fortsatt via `Mail::raw()`. Den får dermed biblioteket gratis.
4. **Ingen andre filer skal lenger snakke med Postmark direkte.** Søk etter `postmarkapp`, `curl_init` og `X-Postmark` til slutt.

Skisse, ikke ferdig kode:

```php
public static function raw(string $to, string $subject, string $html, string $text, array $opt = []): bool
{
    $r = email_transactional(null, $to, $subject, $html, true, [], $text, [], true, $opt + [
        'template' => 'raw',
        'reply_to' => $GLOBALS['postmark_api']['replyTo'] ?? null,
    ]);
    // DUPLICATE betyr at e-posten allerede er sendt, og er ikke en feil for kalleren.
    self::$lastError = $r->ok || $r->code === 'DUPLICATE' ? '' : trim("$r->code $r->ref $r->detail");
    return self::$lastError === '';
}
```

`Mail::send()` kan fortsatt skrive til tabellen `emails`, men statusen hentes fra `MailResult`: `stored` blir `file`, `accepted` blir `sent`, og alt annet blir `failed` med `Mail::$lastError` som feiltekst. Om tabellen `emails` skal fjernes på sikt, avgjøres i `contracts.md`. Spør Kim før du endrer skjemaet.

### Duplikatsperre per mal (viktig)

Biblioteket stopper duplikater. Regelen avhenger av hva du sender i `$opt`:

- **Med `ref_type` + `ref_id`:** Samme mal til samme mottaker for samme referanse sendes **bare én gang, for alltid** (kvitteringen lagres i 24 måneder). Innholdet spiller ingen rolle.
- **Med `dedupe_key`:** Nøkkelen bestemmer alene hva som er duplikat.
- **Uten noen av dem:** Bare identisk mal, mottaker, emne og innhold innen 5 minutter er duplikat.

Det gir denne tabellen for Din egen sang:

| Mal | `$opt` | Hvorfor |
|---|---|---|
| `ordrebekreftelse`, `tekstutkast`, `kansellert`, `refundert` | `ref_type => 'order'`, `ref_id => $orderId` | Skal komme én gang per ordre. En Vipps-webhook som kjøres to ganger gir da ikke to bekreftelser, selv om `login_url` er ny hver gang. |
| `sang-klar` | ref som over, pluss `dedupe_key => "sang-klar:$orderId:" . $row['delivered_at']` | Sendes på nytt etter en retting. `delivered_at` endres ved hver levering. |
| `retting-mottatt` | ref som over, pluss `dedupe_key => "retting-mottatt:$orderId:$deadline"` | En ordre kan få flere rettinger. Fristen er ny hver gang. |
| `innloggingslenke` | `user_triggered => true`, **ingen ref** | Med `ref_type => 'customer'` kunne kunden aldri fått en ny lenke. |
| auth-maler | `template => 'auth'`, `user_triggered => true` for glemt passord, **ingen ref** | Samme grunn. |

`template` bør alltid settes til malnavnet. Da kan adminpanelet filtrere på det.

### Transaksjoner

Biblioteket bruker databasen selv og krever en ledig forbindelse med autocommit. **Send aldri inne i `begin_transaction()` … `commit()`.** Da får du `INTERNAL_ERROR`. Send etter `commit()`. Per i dag sendes ingen e-post inne i en transaksjon (`Wizard.php` og `bin/cron.php` har transaksjoner uten e-post), men sjekk dette ved hver endring.

---

## 3. Installasjon

Fra prosjektroten:

```powershell
composer require steinhaug/email_routes_hq
```

Det installerer pakken fra Packagist sammen med `phpmailer/phpmailer`, `wildbit/postmark-php` og `guzzlehttp/guzzle`.

Det trengs ingen ny `require`. `src/bootstrap.php` laster allerede `vendor/autoload.php`, og den laster `email_transactional()`, `email_broadcast()` og `email_dispatch()` automatisk.

---

## 4. Funksjonene

Alle tre har samme parametere og returnerer et `MailResult`-objekt.

```php
email_transactional($from, $to, $subject, $body, $is_html = true, $attachments = [], $altBody = null, $headers = [], $postmark = true, array $opt = []): MailResult
email_broadcast(    /* samme parametere */ ): MailResult
email_dispatch(     /* samme parametere */ ): MailResult
```

| Funksjon | Bruk i Din egen sang | Transport |
|---|---|---|
| `email_transactional()` | **All hendelsesstyrt e-post:** ordre, innlogging, auth og varsler til admin. | Postmark, strømmen `stream_transactional` (eller `stream_internal` med `category => 'internal'`). |
| `email_broadcast()` | **Bare nyhetsbrev/kampanjer,** ett kall per mottaker. | Postmark, strømmen `stream_broadcast`. Må være en egen Broadcast-strøm, ikke den samme som transaksjonsstrømmen. |
| `email_dispatch()` | **Brukes ikke.** | Bare SMTP. |
| `email_dispatch_legacy()` | Brukes ikke (utfaset). | |

### Parametere

| Parameter | Betydning |
|---|---|
| `$from` | `null` gir standardavsender (se del 5). Ellers `'a@b.no'` eller `['a@b.no', 'Navn']`. |
| `$to` | Én mottaker: `'a@b.no'` eller `['a@b.no', 'Navn']`. Én mottaker per kall. |
| `$subject`, `$body` | Emne og innhold. `$is_html = true` betyr at `$body` er HTML. |
| `$altBody` | Ren tekst-versjon. Send alltid med når `$body` er HTML (malene i `templates/email/` gir allerede `text`). |
| `$attachments` | Se under. |
| `$headers` | Ekstra headere (X-headere, List-ID og lignende). Sjelden nødvendig. |
| `$postmark` | Ignoreres. Beholdt for posisjonskompatibilitet. Send `true`. |
| `$opt` | Se under. Bruk navngitt argument: `opt: [...]`. |

### `$opt`

| Nøkkel | Betydning |
|---|---|
| `template` | Malnavn til loggen og adminfilteret. Standard er funksjonsnavnet. |
| `ref_type`, `ref_id` | Forretningsreferanse, for eksempel `'order'` og `$orderId`. Gir sperre mot dobbel sending (del 2) og historikk per ordre i admin. |
| `dedupe_key` | Egen nøkkel for duplikatsperren. Overstyrer standardregelen. |
| `user_triggered` | `true` for e-post en besøkende kan utløse (innloggingslenke, glemt passord, kontaktskjema). Slår på grensen per IP. Innholdet skal være en fast mal uten fritekst fra brukeren. |
| `category` | `'internal'` for varsler til egne adresser. Går via `stream_internal` hvis den er satt. |
| `reply_to` | Svaradresse. |
| `force_resend`, `resend_of` | Bare for betrodd adminkode som sender på nytt. Sett aldri fra brukerinput. |

### Vedlegg

```php
$attachments = [
    ['type' => 'file',   'path' => ROOT.'/storage/x.pdf', 'name' => 'Kvittering.pdf'],
    ['type' => 'string', 'data' => $pdfBytes, 'name' => 'Faktura.pdf', 'mime' => 'application/pdf'],
    ['type' => 'inline', 'filename' => ROOT.'/ui/img/logo.png', 'cid' => 'logo', 'name' => 'logo.png'],
];
// I HTML: <img src="cid:logo">
```

Innholdstypen settes med `mime`, ellers gjettes den fra filendelsen. Bruk bare stier som koden selv har bestemt, aldri stier fra brukerinput.

### `MailResult`

| Felt | Innhold |
|---|---|
| `ok` | `true` når e-posten er akseptert av Postmark (`accepted`) eller lagret som `.eml` i diskmodus (`stored`). |
| `status` | `accepted`, `stored`, `failed`, `blocked` eller `unknown`. |
| `code` | Feilkode (del 6), `null` når alt gikk bra. |
| `ref` | `MAIL-123`, logg-ID-en. Vis den gjerne til admin ved feil. |
| `transport` | `postmark`, `smtp` eller `eml`. |
| `provider_message_id` | Postmarks MessageID. |
| `detail` | Teknisk feiltekst fra leverandøren, renset for nøkler og passord. Bare for logg og admin, aldri for kunden. |

Et objekt er alltid sant i PHP. Test `$r->ok`, ikke `if ($r)`.

---

## 5. Oppstart og oppsett

Biblioteket må få databaseforbindelsen og oppsettet én gang per forespørsel, før første sending:

```php
email_routes_configure($mysqli, $mail_conf);
```

- **`$mysqli`** er prosjektets eksisterende forbindelse. `Mysqli2` arver fra `mysqli` og fungerer direkte.
- **Tabellene opprettes automatisk** ved første kall: `{table_prefix}log`, `state`, `alert` og `receipt`. Når de finnes, koster sjekken én enkel spørring.
- **Kall den utenfor en åpen transaksjon,** fordi CREATE TABLE avslutter en transaksjon.
- **Tom eller manglende konfigurasjon** kaster `RuntimeException('error missing credentials')`. Sendekall uten `configure` kaster ikke, men returnerer `CONFIG_MISSING` og skriver en linje i PHP-feilloggen.

### Plassering i Din egen sang

Kravet er bare at kallet kommer etter at `$mysqli` er koblet til, og før første sending. Legg det i `src/bootstrap.php` rett etter linjen `SET time_zone` og før `require __DIR__ . '/auth/bootstrap.php'`. Rekkefølgen blir: `credentials.php` → `vendor/autoload.php` → `config.php` → `$mysqli` → `email_routes_configure()` → `auth/bootstrap.php`. Alt kallet trenger, også `MAIL_DIR`, finnes da allerede. Auth har ingenting med e-postoppsettet å gjøre, og `MAIL_DIR` skal ikke stå i `src/auth/config.local.php`. Oppsettet bygges fra den eksisterende `$GLOBALS['postmark_api']` i `credentials.php`, så **det trengs ingen nye hemmeligheter** og ingen endring i `credentials_example.php`.

```php
$pm = $GLOBALS['postmark_api'];
// MAIL_DIR er en bryter: definert = skriv til disk i stedet for å sende. Ikke definert = ekte sending, også lokalt.
if (defined('MAIL_DIR')) is_dir(MAIL_DIR) || mkdir(MAIL_DIR, 0775, true); // dev_dir må finnes
email_routes_configure($mysqli, [
    'env'          => defined('MAIL_DIR') ? 'dev' : 'production',
    'table_prefix' => $mysql_prefix . 'mail_',      // gir diegsa_mail_log osv.
    'from_email'   => $pm['from'],
    'from_name'    => BRAND,
    'dev_dir'      => defined('MAIL_DIR') ? MAIL_DIR : '',
    'webroot'      => ROOT . '/www',                 // dev_dir nektes inne i webroten
    'postmark'     => [
        'server_token'         => $pm['token'],
        'stream_transactional' => $pm['stream'],     // 'outbound'
        'stream_broadcast'     => $pm['broadcast'],  // egen Broadcast-strøm
        'timeout'              => 10,
    ],
]);
```

`BRAND` er definert i `src/config.php`, som lastes før dette.

### Alle nøkler i `$mail_conf`

| Nøkkel | Påkrevd | Betydning |
|---|---|---|
| `env` | ja | `'production'` sender ekte e-post, uansett om installasjonen er lokal eller på en server. `'dev'` er diskmodus: skriver `.eml` til `dev_dir` for alle tre funksjonene. Andre verdier gir `CONFIG_MISSING`. |
| `from_email`, `from_name` | ja | Standardavsender når `$from` er `null`. Adressen må være verifisert i Postmark. |
| `table_prefix` | nei | Standard `mail_`. Bare `A-Z`, `0-9` og `_`. |
| `dev_dir` | i diskmodus | Eksisterende katalog utenfor webroten. |
| `webroot` | nei | Prosjektets dokumentrot, slik at biblioteket kan nekte `dev_dir` der også i CLI. |
| `postmark.server_token` | for Postmark | Server API Token. Tom verdi betyr at Postmark ikke er konfigurert. |
| `postmark.stream_transactional` | for Postmark | Transaksjonsstrøm, vanligvis `outbound`. |
| `postmark.stream_internal` | nei | Egen strøm for `category => 'internal'`. Faller tilbake til transaksjonsstrømmen. |
| `postmark.stream_broadcast` | for nyhetsbrev | Broadcast-strøm. Uten den gir `email_broadcast()` `CONFIG_MISSING`. |
| `postmark.stream_transactional_sender`, `postmark.stream_broadcast_sender` | nei | Egen standardavsender per strøm når `$from` er `null`. Tom verdi gir `from_email`. |
| `postmark.timeout` | nei | Sekunder, standard 10. |
| `smtp.*` | nei | `host`, `port`, `encryption`, `username`, `password`, `timeout`. Ikke i bruk i Din egen sang. |
| `limits.*` | nei | Se del 6. |

### Lokalt: ekte sending som standard, diskmodus som bryter

En lokal installasjon skal sende ekte e-post via Postmark, akkurat som produksjon. Diskmodus er en bryter man slår på når man vil unngå utsending, for eksempel ved testing med ekte kundeadresser, eller når man ikke har e-posttilgang.

- **Hvor bryteren står:** `MAIL_DIR` defineres i `credentials.php`, som er forskjellig per miljø og lastes først. Legg den utkommentert i `credentials_example.php`: `// define('MAIL_DIR', __DIR__ . '/logs/mail'); // Diskmodus: .eml i stedet for sending`. Bare Kim skriver i `credentials.php` (`AGENTS.md`).
- **Ekte sending (standard):** Linjen er kommentert ut, og `MAIL_DIR` er ikke definert.
- **Diskmodus (bryter):** Ta linjen inn i `credentials.php`. Da blir `env` `'dev'`, og e-postene skrives som `.eml` til `logs/mail/`. Du åpner dem i Outlook eller Thunderbird og ser e-posten nøyaktig slik den sendes, med vedlegg og inline-bilder. De gamle `.html`/`.txt`-filene lages ikke lenger.

Lokale sendinger logges og teller mot kvotene i den lokale databasen, uansett modus. Ekte lokale sendinger vises også i Postmarks aktivitetslogg og teller mot Postmark-kvoten. Ved mye testing kan du treffe `RATE_LIMITED` eller `DUPLICATE`. Det er riktig oppførsel.

---

## 6. Sikkerhet, feilmeldinger og database

### Hva som logges

Hvert forsøk gir én rad i `diegsa_mail_log`, også når forsøket stoppes.

| Lagres | Lagres aldri |
|---|---|
| funksjon, mal, mottaker, hash av mottaker, besøkendes IP og skriptet som sendte (ved webforespørsler), `ref_type`/`ref_id`, status, feilkode, renset feiltekst, transport, Postmarks MessageID, tidspunkter | emne, meldingstekst, vedlegg, Postmark-token, SMTP-passord |

En rad skrives som `pending` før sendingen. Krasjer PHP midt i en sending, blir raden stående og vises i admin som `SEND_UNKNOWN` etter 10 minutter. Da skal ingen sende på nytt før det er sjekket i Postmark om e-posten faktisk gikk.

### Feilkoder (`$r->code`)

| Kode | Betyr | Hva du gjør |
|---|---|---|
| `null` | OK | |
| `DUPLICATE` | Allerede sendt (del 2). | Behandle som OK. |
| `RATE_LIMITED` | Kvote nådd for mottaker, IP eller nyhetsbrev. | Vis `MailAdmin::userMessage()` til brukeren. |
| `MAIL_HALTED` | Sikringen er utløst: unormalt mange e-poster. All sending står stille. | Admin undersøker og aktiverer igjen i panelet. |
| `CONFIG_MISSING` | Mangler `configure`, token eller strøm, eller `email_dispatch()` uten SMTP. | Rett oppsettet. |
| `INVALID_RECIPIENT` | Ugyldig adresse, eller linjeskift i adresse eller emne (header injection). | Valider input. |
| `AUTH_FAILED` | Postmark avviste token. | Sjekk token. |
| `RECIPIENT_SUPPRESSED` | Mottakeren er blokkert i Postmark (bounce eller spamklage). | Ikke send på nytt. |
| `PROVIDER_RATE_LIMITED`, `TRANSPORT_UNAVAILABLE` | Postmark er overbelastet eller utilgjengelig. | Prøv senere. |
| `SEND_FAILED` | Postmark avviste meldingen. Se `detail`, for eksempel en uverifisert avsender. | Rett årsaken. |
| `SEND_UNKNOWN` | Uvisst om meldingen gikk (tidsavbrudd eller krasj). | Sjekk Postmark før ny sending. |
| `INTERNAL_ERROR` | Databasefeil, feil i vedlegg eller sending inne i en transaksjon. Se `detail` og PHP-feilloggen. | Rett feilen. |

**Biblioteket faller aldri tilbake til en annen transport.** Feiler Postmark, prøves ikke SMTP. Feilen logges og returneres.

### Volumgrenser (`limits`, standardverdier)

| Nøkkel | Standard | Betyr |
|---|---|---|
| `dedupe_minutes` | 5 | Vindu for innholdsbasert duplikat uten ref. |
| `recipient_hour` | 20 | Maks e-poster til én mottaker per time. |
| `ip_hour` | 5 | Maks brukerutløste e-poster (`user_triggered`) per IP per time. |
| `installation_hour` / `installation_day` | 300 / 2000 | Sikringen. Overskrides grensen, stopper all sending med `MAIL_HALTED` til admin aktiverer igjen. |
| `broadcast_hour` / `broadcast_day` | 300 / 2000 | Egen kvote for `email_broadcast()`. |

Prosjektets egen `RateLimiter` for innloggingslenker kan stå. Bibliotekets IP-grense kommer i tillegg.

### Meldinger til brukeren

Vis aldri `code` eller `detail` til kunden. Bruk:

```php
use Steinhaug\EmailRoutesHq\MailAdmin;
MailAdmin::userMessage('checkout', $r->code);        // «Bestillingen er registrert. Vi kunne dessverre ikke sende ordrebekreftelsen …»
MailAdmin::userMessage('forgot_password', $r->code); // alltid samme tekst, avslører ikke om adressen finnes
```

En betaling eller bestilling skal aldri feile fordi e-posten feilet. Ordren er lagret, og e-posten kan sendes på nytt fra admin.

### Adminpanel

`MailAdmin` viser feil siste døgn, varsler (blant annet `MAIL_HALTED`) og en filtrerbar sendelogg. Det har knapper for testmail og for å aktivere sending igjen. Forslag til Din egen sang:

1. **Egen side:** Ny rute `/admin/epostlogg` i `src/routes.php` og ny side `www/pages/admin/email-log.php`. Admin-rutene krever allerede innlogget admin i `www/index.php`.
2. **Ordrehistorikk:** I `www/pages/admin/order.php` vises e-posthistorikken for ordren med `$admin->history(['ref_type' => 'order', 'ref_id' => $id])`.

```php
use Steinhaug\EmailRoutesHq\MailAdmin;
$admin = new MailAdmin($mysqli, $mysql_prefix . 'mail_');
$_SESSION['mail_csrf'] ??= bin2hex(random_bytes(32));
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mail_action'])) {
    $sendTest = fn() => email_transactional(null, $GLOBALS['postmark_api']['from'], 'Testmail fra e-postloggen',
        'Testmelding fra admin.', false, opt: ['template' => 'admin_test', 'dedupe_key' => 'admin_test:' . bin2hex(random_bytes(8))]);
    $resend = fn() => throw new RuntimeException('Send på nytt gjøres fra ordrevisningen.');
    try { $msg = $admin->handle($_POST, $_SESSION['mail_csrf'], $sendTest, $resend); }
    catch (RuntimeException $e) { $msg = $e->getMessage(); }
    // Omdiriger med 303 (POST-redirect-GET) og vis $msg.
}
$admin->render($mail_conf, $_GET, $_SESSION['mail_csrf']); // skriver HTML
```

Referanseeksempelet er `public_html/admin/email-log.php` i bibliotekets repo. Panelet bruker sin egen CSRF-nøkkel. Panelet skriver tider slik databasen gir dem. Din egen sang kjører forbindelsen i UTC, så tidene vises i UTC.

### Database

| Tabell | Innhold |
|---|---|
| `diegsa_mail_log` | Én rad per forsøk (se over). |
| `diegsa_mail_state` | Tellere og status for sikringen. |
| `diegsa_mail_alert` | Varsler til admin. |
| `diegsa_mail_receipt` | Duplikatkvitteringer for e-post med ref: hash av nøkkel og mottaker, og logg-ID. Overlever anonymisering, så en gammel ordre ikke får ny bekreftelse. |

**Migreringer:** `AGENTS.md` sier at databaseendringer bare skjer som nye migreringsfiler. Disse tabellene eies av biblioteket og opprettes av `email_routes_configure()`. Prosjektets migreringer skal ikke lage eller endre dem. Før tabellene opp i `ai-docs/contracts.md` som bibliotekets tabeller, og avklar med Kim at dette unntaket er greit.

**Personvern og vedlikehold:** Kjør vedlikehold én gang i døgnet. Etter 90 dager settes mottaker, IP og feiltekst til NULL, og etter 24 måneder slettes raden. Legg det i `bin/cron.php`, som allerede kjører hvert 10. minutt, men begrens det til én gang per døgn:

```php
// Bibliotekets e-postlogg: anonymiser etter 90 dager, slett etter 24 måneder. Én gang per døgn.
if (date('H:i') < '00:10') (new Steinhaug\EmailRoutesHq\MailAdmin($mysqli, $mysql_prefix . 'mail_'))->maintain(90, 24);
```

Personvernerklæringen (`src/content/pages.php`) nevner allerede Postmark. Legg til at sendeloggen lagrer mottakeradresse i 90 dager og en anonym kvittering i 24 måneder.

---

## 7. Sjekkliste for ferdig integrasjon

- [ ] `composer require` kjørt, og `vendor/steinhaug/email_routes_hq` finnes.
- [ ] `email_routes_configure()` er lagt i `src/bootstrap.php`. Tabellene `diegsa_mail_*` er opprettet ved første sidevisning.
- [ ] `Mail::raw()` bruker `email_transactional()`. Ingen curl mot Postmark er igjen i prosjektet.
- [ ] `Mail::send()` sender `template`, ref og `dedupe_key` etter tabellen i del 2.
- [ ] Lokalt med ekte sending: hver mal er utløst én gang til en egen adresse, mottatt og kontrollert, og vises som `accepted` i loggen.
- [ ] Lokalt i diskmodus (`MAIL_DIR` aktiv): én mal gir en `.eml` i `logs/mail/`, og ingenting sendes.
- [ ] Dobbel webhook for samme ordre gir én `ordrebekreftelse` og én `DUPLICATE` i loggen.
- [ ] To rettinger på samme ordre gir to `retting-mottatt`.
- [ ] Adminside for e-postloggen virker, og testmail-knappen gir en rad i loggen.
- [ ] Vedlikehold er lagt i `bin/cron.php`.
