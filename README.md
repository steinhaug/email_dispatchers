# Email Routes HQ

Felles PHP-modul for én mottaker per kall. Hver installasjon har sin egen database, sitt eget volumvern og sin egen transportkonfigurasjon. En vellykket produksjonssending betyr at transportøren har akseptert meldingen.

Se [integrasjonsguiden](ai-docs/email_routes_hq_documentation-v1.0.md) for en komplett gjennomgang av funksjonene, oppsettet, feilkodene og adminpanelet, med et ekte prosjekt som eksempel. Se også [versjonshistorikken](HISTORY.md).

## Ta modulen i bruk

### Installer

```sh
composer require steinhaug/email_routes_hq
```

Vertens `vendor/autoload.php` laster `email_dispatch()`, `email_transactional()` og `email_broadcast()` automatisk. Kall `email_routes_configure($mysqli, $mail_conf)` i applikasjonens oppstart før du sender, med vertens eksisterende MySQLi-forbindelse. Tabellene opprettes automatisk ved første kall, med navnene `{table_prefix}log`, `state`, `alert` og `receipt` (standardprefiks `mail_`). Når de finnes, koster sjekken én enkel spørring per kall. Mangler databasebrukeren CREATE-rettighet, skrives en linje til PHP-feilloggen, og sendinger gir `INTERNAL_ERROR` til tabellene er opprettet med `bin/mail-install.php` eller `schema.sql`. Kall `configure` utenfor en åpen transaksjon, fordi CREATE TABLE avslutter den. Initialisering med tom eller utelatt konfigurasjon kaster `RuntimeException('error missing credentials')`. Sendekall uten initialisering kaster ikke, men returnerer `CONFIG_MISSING` og skriver en linje til PHP-feilloggen, siden databasen ikke er kjent ennå.

### Konfigurer installasjonen

1. Ved utvikling i bibliotekets egen prosjektrot installerer du avhengighetene med `composer install`. Kopier `_credentials.php` til `credentials.php` i prosjektroten og fyll inn konfigurasjonen. Opprett databasen og kjør `php bin/mail-install.php` for å opprette tabellene fra `schema.sql`. Biblioteket bruker PHP 8.1 eller nyere med mysqlnd, mysqli og curl.
2. Fjern den gamle definisjonen av `email_dispatch` når løsningen tar i bruk Composer-autoload for dette biblioteket. PHP kan bare registrere den globale funksjonen én gang.
3. Last konfigurasjonen fra vertsapplikasjonen. Behold hemmeligheter utenfor webroten. Gi modulen en ledig MySQLi- eller Mysqli2-forbindelse med autocommit. La kallet skje etter at forretningstransaksjonen er committet.

```php
require __DIR__.'/vendor/autoload.php';
$mail_conf = [
    'env' => 'production',
    'from_email' => 'ordre@example.org',
    'from_name' => 'Eksempelbutikken',
    'postmark' => [
        'server_token' => getenv('POSTMARK_SERVER_TOKEN'),
        'stream_transactional' => 'outbound',
        'timeout' => 10,
    ],
    'smtp' => [
        'host' => getenv('SMTP_HOST'),
        'port' => 587,
        'encryption' => 'tls',
        'username' => getenv('SMTP_USERNAME'),
        'password' => getenv('SMTP_PASSWORD'),
        'timeout' => 10,
    ],
];
email_routes_configure($mysqli, $mail_conf);
$result = email_transactional(null, $customerEmail, $subject, $html, opt: [
    'template' => 'order_confirmation', 'ref_type' => 'order', 'ref_id' => $orderId,
]);
$customerNotice = \Steinhaug\EmailRoutesHq\MailAdmin::userMessage('checkout', $result->code);
```

Bruk en verifisert avsender i Postmark. Med `null` som avsender brukes `from_email`. Når meldingen går via Postmark, brukes i stedet `postmark.stream_transactional_sender` (transaksjonell og intern) eller `postmark.stream_broadcast_sender` (nyhetsbrev) hvis den er satt. Navnet hentes alltid fra `from_name`. I produksjon bruker `email_dispatch` SMTP. I et oppsett med Postmark-token bruker `email_transactional` Postmark. `category => 'internal'` bruker `postmark.stream_internal` når den er satt, ellers `stream_transactional`. I et rent SMTP-oppsett går transaksjonsmeldinger via SMTP. Etter initialisering loggføres manglende transport eller strøm som `CONFIG_MISSING`. Etter et sendeforsøk avsluttes kallet med transportens resultat.

### Nyhetsbrev fra EasyWebshop

Kjør `migrations/001-broadcast-category.sql` ved oppgradering fra skjemaet med sperret broadcast. Bytt ut `mail_log` i filen hvis du bruker et annet `table_prefix`. Nye installasjoner får skjemaet automatisk. Sett `postmark.stream_broadcast` til ID-en for kundens Postmark Broadcast-strøm med avmeldingshåndtering. Kall funksjonen fra nyhetsbrevjobben én gang per mottaker. Les gjeldende abonnementsstatus i webshopens database før hvert kall.

```php
$result = email_broadcast(null, $email, $subject, $html, opt: [
    'template' => 'newsletter', 'ref_type' => 'campaign', 'ref_id' => $campaignId,
]);
```

Samme kampanje og mottaker dedupliseres ved ny kjøring. Utviklingsmodus lagrer EML. I et rent SMTP-oppsett går også nyhetsbrev via SMTP. Med Postmark-token krever broadcast en egen Postmark Broadcast-strøm, og SMTP trengs ikke. Egen kvote settes med `limits.broadcast_hour` og `limits.broadcast_day` (standard 300 og 2000). EasyWebshop må selv planlegge utsendelsen, håndtere `RATE_LIMITED` og synkronisere avmeldinger til sitt abonnentregister.

Sendefunksjonene beholder parameterrekken `from, to, subject, body, is_html, attachments, altBody, headers, postmark, opt`. Det gamle flagget `postmark` beholdes for posisjonskompatibilitet. Transportmatrisen styrer valget. Et adressepar har formatet `[adresse, visningsnavn]`. Bruk `opt['reply_to']` for svaradresse. Vedlegg støtter `file` (path, name), `string` (data som rå byte, name) og `inline` (filename, cid). Innholdstype settes med `type` eller `mime`, ellers gjettes den fra filendelsen i `name`. Bruk `<img src="cid:...">` i HTML for inline-bilder. Bruk betrodde vedleggsstier og metadata. Ekstra headere kan være X-headere, List-ID, Precedence eller Auto-Submitted innenfor transportens validering.

`template` er valgfri og blir funksjonsnavnet (`dispatch`, `transactional`, `broadcast`) når den mangler. Et eget malnavn gjør loggen lettere å filtrere. Sendefunksjonene returnerer `MailResult`, og et objekt er alltid sant i PHP. Gamle kallere som tester returverdien som null eller feiltekst, må migreres til `$result->ok` eller til `email_dispatch_legacy`. Uten forretningsreferanse regnes bare samme mal, mottaker, emne og innhold innen `dedupe_minutes` som duplikat. Med `ref_type`/`ref_id` sendes samme mal til samme mottaker bare én gang, uavhengig av innhold.

## Volumvern og feil

Konfigurer positive heltall under `limits`. Standard er `dedupe_minutes=5`, `recipient_hour=20`, `ip_hour=5`, `installation_hour=300` og `installation_day=2000`. Alle forsøk som får sendetillatelse teller mot kvotene, også ved leverandørfeil. En fastlåst eller ukjent sending kan kreve manuell vurdering. Sett `user_triggered => true` for kontaktskjema, GDPR og glemt passord. Bruk en fast mal uten fritekst fra innsenderen. Begrensningen bruker serverens REMOTE_ADDR. Konfigurer eventuell betrodd proxy i webserveren.

Med `env => 'dev'` skriver modulen MIME-meldinger til en eksisterende privat katalog angitt i `dev_dir`. Oppgi også `webroot` når vertens dokumentrot ikke er synlig i CLI. Utvikling bør bruke egen database slik at utviklingstrafikk har egne kvoter og duplikatnøkler. Databasefeil før reservasjon gir INTERNAL_ERROR uten loggreferanse. Ved usikkerhet etter reservasjon gis SEND_UNKNOWN. Undersøk historikken før manuell resending.

## Admin og daglig vedlikehold

Prosjektets egen loggleser ligger i `public_html/index.php`. Start den lokalt med `php -S 127.0.0.1:8972 -t public_html` og åpne `http://127.0.0.1:8972/`. Under en ordinær webserver må denne katalogen være dokumentrot og webserveren må begrense tilgang til administratorer via autentisering med REMOTE_USER. Loggleseren bruker GET, viser 50 rader om gangen og lar deg filtrere på e-posttype, status, mal og forretningsreferanse.

Prosjektets eksempler og CLI-verktøy leser `credentials.php` via `mail-bootstrap.php`. Malen `_credentials.php` viser MySQL-, avsender-, SMTP- og Postmark-innstillingene. Den lokale `credentials.php` ligger utenfor dokumentroten `public_html` og er utelatt fra Git og pakkearkiver. Opprett katalogen i `dev_dir` for lokal EML-test med `env => 'dev'`.

Easy Webshop-eksempelet består av `public_html/admin/email-log.php` og `public_html/admin/__shell_template.php`. Legg begge i vertens adminkatalog. Vertens `func.inc.php` laster Composer og leverer `$mysqli` og eventuelt `$mail_conf`. Åpne `email-log.php` som innlogget administrator for å se de siste feilene, varsler og sendeloggen. Siden har knapper for testmail til `from_email` og for å aktivere utsendelse igjen etter `MAIL_HALTED`. «Send på nytt» krever forretningsdata og hører hjemme i ordrevisningen: send `canResend: true` til `render()` der du har en `$resend` som kan bygge meldingen på nytt. For integrasjoner som tilbyr sending eller reaktivering, kontroller administratorrettighetene også for POST og bruk en tilfeldig CSRF-nøkkel per adminsesjon.

```php
$admin = new \Steinhaug\EmailRoutesHq\MailAdmin($mysqli, $mail_conf['table_prefix'] ?? 'mail_');
$_SESSION['mail_csrf'] ??= bin2hex(random_bytes(32));
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mail_action'])) {
    $flash = $admin->handle($_POST, $_SESSION['mail_csrf'], $sendTest, $resend);
    // Lagre flashmeldingen og omdiriger etter vertssystemets vanlige POST-flyt.
} else {
    $admin->render($mail_conf, $_GET, $_SESSION['mail_csrf']);
}
$orderHistory = $admin->history(['ref_type' => 'order', 'ref_id' => $orderId]);
```

`$sendTest()` sender en testmal til installasjonens avtalte testmottaker og returnerer MailResult. `$resend($row, $opt)` gjenoppbygger meldingen fra vertens forretningsdata og bruker opprinnelig funksjon, mal, mottaker, referanse og eventuell egen dedupe-nøkkel. Send videre `force_resend` og `resend_of` fra panelet. Kun betrodd adminkode skal kunne sette disse feltene. Meldingstekst og emne lagres aldri for resending.

Kjør `php bin/mail-maintain.php` daglig i hver installasjon. Du kan oppgi en egen bootstrapfil som argument. Bootstrapfilen returnerer en array med `db` (MySQLi-forbindelse), og eventuelt `anonymize_days` og `delete_months`. Standard er anonymisering etter 90 dager og sletting av loggrader etter 24 måneder. Beskriv behandlingen i vertens personvernerklæring. Begrens tilgang til utviklingskatalogen og slett testmeldinger når de ikke lenger trengs.

## Verifikasjon

Kjør `php public_html/mailtest.each.php` etter installasjon. Den bruker én vanlig tekstmelding per sendefunksjon til installasjonens `from_email` og skriver status, transport og eventuell loggreferanse. Med `env => 'dev'` lagres tre EML-filer. Med produksjonsoppsettet kontaktes transportørene.

`bin/mail-install.php` og `public_html/mailtest.each.php` tar også en valgfri sti til en PHP-bootstrapfil. Filen returnerer `['db' => $mysqli, 'mail' => $mail_conf]`. Installatøren bruker bare `db`, og kan kjøres på nytt med samme skjema. Bruk migrasjonen over ved oppgradering fra det eldre skjemaet.

Kjør `php tests/transport.php`, `php tests/dispatch.php` og `php tests/concurrency.php`. MySQL-testene bruker `MAIL_TEST_MYSQL_PORT` på localhost og eventuelt `MAIL_TEST_MYSQL_USER` og `MAIL_TEST_MYSQL_PASSWORD`. Hver test oppretter og fjerner sitt eget tilfeldig navngitte skjema. Testene bruker syntetiske meldinger uten ekstern e-postutsending.

Referansebundne meldinger beholder en separat duplikatkvittering med nøkkelhash, mottakerhash og logg-ID etter at detaljloggen utløper. Det gjør at en gammel ordre fortsatt kan gjenkjennes. Ta også denne lagringen med i vertens beskrivelse av databehandlingen.
