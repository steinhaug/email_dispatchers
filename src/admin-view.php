<?php
// Included only by MailAdmin::render() after the host authorizes the administrator.
if (!isset($this) || !$this instanceof \Steinhaug\EmailRoutesHq\MailAdmin) {
    return;
}
$escape = static fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$text = static fn ($key) => is_scalar($filter[$key] ?? '') ? $escape($filter[$key] ?? '') : '';
$route = static fn ($value) => ['smtp' => 'SMTP', 'postmark' => 'Postmark', 'eml' => 'lokal EML-lagring'][$value ?? ''] ?? 'mangler transport';
$statusNames = ['pending' => 'Pågår', 'accepted' => 'Akseptert', 'failed' => 'Feilet',
    'unknown' => 'Ukjent', 'blocked' => 'Blokkert', 'stored' => 'Lagret lokalt'];
$action = static function ($name, $label, $id = null) use ($escape, $csrfToken) { ?>
    <?php if ($csrfToken === '') { return; } ?>
    <form method="post">
        <input type="hidden" name="mail_csrf" value="<?= $escape($csrfToken) ?>">
        <input type="hidden" name="mail_action" value="<?= $escape($name) ?>">
        <?php if ($id !== null) { ?><input type="hidden" name="mail_id" value="<?= $escape($id) ?>"><?php } ?>
        <button type="submit"><?= $escape($label) ?></button>
    </form>
<?php }; ?>
<section aria-label="E-postadministrasjon">
    <h2>E-postutsendelse</h2>
    <p>Ordrebekreftelser: <?= $route($transactional) ?>. Generell e-post: <?= $route($dispatch) ?>. Nyhetsbrev: <?= $route($broadcast) ?>.</p>
    <?php $action('test', 'Send testmail'); ?>
    <?php if ($alerts) { ?>
        <h3>Varsler</h3>
        <ul><?php foreach ($alerts as $alert) {
            $code = $alert['error_code']; ?>
            <li>
                <?= $escape(self::reason($code)) ?>
                <?php if (isset($alert['function'])) { ?> (<?= $escape($alert['function']) ?>)<?php } ?>
                <?php if (isset($alert['total'])) { ?> <?= (int) $alert['total'] ?> siste time.<?php } ?>
                <a href="?<?= $escape(http_build_query(['error_code' => $code])) ?>">Vis i historikk</a>
                <?php if ($code === 'MAIL_HALTED') { $action('reactivate', 'Aktiver utsendelse igjen'); } ?>
            </li>
        <?php } ?></ul>
    <?php } ?>
    <nav aria-label="Loggvisning"><a href="?view=issues" <?= $issues ? 'aria-current="page"' : '' ?>>Feil siste døgn</a>
        · <a href="?view=all" <?= !$issues ? 'aria-current="page"' : '' ?>>Hele sendeloggen</a></nav>
    <h3><?= $issues ? 'Feil og usikre sendinger siste døgn' : 'E-posthistorikk' ?></h3>
    <?php if ($issues && !$history && count($filter) === 1) { ?>
        <p>Ingen sendefeil registrert siste døgn.</p>
    <?php } else { ?>
    <form method="get">
        <input type="hidden" name="view" value="<?= $issues ? 'issues' : 'all' ?>">
        <label>Transport <select name="transport"><option value="">Alle</option>
            <?php foreach (['postmark'=>'Postmark','smtp'=>'SMTP','eml'=>'Lokal EML','none'=>'Ingen'] as $value => $label) { ?><option value="<?= $value ?>" <?= ($filter['transport'] ?? '') === $value ? 'selected' : '' ?>><?= $label ?></option><?php } ?>
        </select></label>
        <label>E-posttype <select name="function"><option value="">Alle typer</option>
            <?php foreach (['transactional','broadcast','dispatch'] as $type) { ?><option value="<?= $type ?>" <?= ($filter['function'] ?? '') === $type ? 'selected' : '' ?>><?= $type ?></option><?php } ?>
        </select></label>
        <label>Status <select name="status"><option value="">Alle</option>
            <?php foreach ($statusNames as $value => $label) { ?><option value="<?= $value ?>" <?= ($filter['status'] ?? '') === $value ? 'selected' : '' ?>><?= $label ?></option><?php } ?>
        </select></label>
        <label>Mal <input name="template" maxlength="64" value="<?= $text('template') ?>"></label>
        <label>Type referanse <input name="ref_type" maxlength="32" value="<?= $text('ref_type') ?>"></label>
        <label>Referanse-ID <input name="ref_id" maxlength="64" value="<?= $text('ref_id') ?>"></label>
        <button type="submit">Filtrer</button>
        <a href="?view=<?= $issues ? 'issues' : 'all' ?>">Nullstill</a>
    </form>
    <table>
        <caption>Siste sendeforsøk</caption>
        <thead><tr><th>Referanse</th><th>Tid</th><th>E-posttype</th><th>Transport</th><th>Mal</th><th>Mottaker</th><th>Status</th><th>Årsak og detaljer</th></tr></thead>
        <tbody>
        <?php foreach ($history as $row) { ?>
            <tr>
                <td>MAIL-<?= (int) $row['id'] ?></td>
                <td><?= $escape($row['created_at']) ?></td>
                <td><?= $escape($row['function']) ?></td>
                <td><?= $escape($row['transport']) ?></td>
                <td><?= $escape($row['template']) ?> <?= $escape(trim($row['ref_type'].' '.$row['ref_id'])) ?></td>
                <td><?= $escape($row['recipient'] ?? '—') ?></td>
                <td><?= $escape($statusNames[$row['status']] ?? $row['status']) ?></td>
                <td>
                    <?= $escape(self::reason($row['error_code'])) ?>
                    <?php if ($row['error_detail'] !== null) { ?>
                        <div><?= $escape($row['error_detail']) ?></div>
                    <?php } ?>
                    <details><summary>Tekniske detaljer</summary>
                        <dl><?php foreach (['category' => 'Kategori', 'stream' => 'Strøm', 'provider_message_id' => 'Meldings-ID',
                            'duration_ms' => 'Varighet i ms', 'origin' => 'Kilde', 'origin_ip' => 'IP', 'origin_script' => 'Skript',
                            'error_code' => 'Feilkode', 'error_detail' => 'Detalj', 'resend_of' => 'Ny sending av loggrad'] as $key => $label) {
                                if ($row[$key] !== null) { ?><dt><?= $label ?></dt><dd><?= $escape($row[$key]) ?></dd><?php }
                            } ?></dl>
                    </details>
                    <?php if ($canResend && $row['recipient'] && in_array($row['status'], ['failed','unknown'], true)) {
                        $action('resend', 'Send på nytt', $row['id']);
                    } ?>
                </td>
            </tr>
        <?php } ?>
        <?php if (!$history) { ?><tr><td colspan="8">Ingen sendeforsøk funnet.</td></tr><?php } ?>
        </tbody>
    </table>
    <?php if (count($history) === 50) {
        $next = array_intersect_key($filter, array_flip(['view','transport','function','template','ref_type','ref_id','status','error_code']));
        $next['before_id'] = end($history)['id']; ?>
        <a href="?<?= $escape(http_build_query($next)) ?>">Eldre sendeforsøk</a>
    <?php } // Pagination ?>
    <?php } // History ?>
</section>
