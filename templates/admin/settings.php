<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Impostazioni'); $currentPath = '/admin/settings'; ob_start(); ?>
<h1><?= $e($t('Impostazioni')) ?></h1>
<?php if (!empty($errors)): ?><div class="errors"><ul><?php foreach ($errors as $er): ?><li><?= $e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<form method="post" action="<?= $e($url('/admin/settings')) ?>">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <div class="flow">
  <div class="card">
  <h2 class="mt-0"><?= $e($t('Sito')) ?></h2>
  <label for="site_name"><?= $e($t('Nome del sito')) ?></label>
  <input type="text" id="site_name" name="site_name" value="<?= $e($values['site_name']) ?>" required maxlength="100">
  <label for="site_url"><?= $e($t('Indirizzo pubblico del sito')) ?></label>
  <input type="text" id="site_url" name="site_url" value="<?= $e($values['site_url'] ?? '') ?>" placeholder="<?= $e($t('https://www.tuodominio.it')) ?>">
  <p class="help"><?= $th('Usato per sitemap.xml, robots.txt e i tag hreflang delle pagine tradotte. Se sposti il sito su un altro dominio usa il {a}cambio di dominio guidato{/a}: sistema anche link, connessioni e passkey.', ['a' => '<a href="' . $e($url('/admin/domain')) . '">', '/a' => '</a>']) ?></p>
  <label for="home_slug"><?= $e($t('Pagina home (slug)')) ?></label>
  <input type="text" id="home_slug" name="home_slug" value="<?= $e($values['home_slug']) ?>" list="slugs" required>
  <datalist id="slugs"><?php foreach ($pages as $p): ?><option value="<?= $e($p['slug']) ?>"><?php endforeach; ?></datalist>
  <p class="help"><?= $e($t('La pagina mostrata all\'indirizzo principale del sito. Se cambi lo slug di questa pagina, qui si aggiorna da solo.')) ?></p>
  <label for="timezone"><?= $e($t('Fuso orario')) ?></label>
  <select id="timezone" name="timezone">
    <?php foreach (\DateTimeZone::listIdentifiers() as $tz): ?><option value="<?= $e($tz) ?>" <?= $tz === ($values['timezone'] ?? '') ? 'selected' : '' ?>><?= $e($tz) ?></option><?php endforeach; ?>
  </select>
  <p class="help"><?= $e($t('Le date del pannello e le pubblicazioni programmate seguono questo fuso (ora legale compresa).')) ?></p>
  <label for="public_csp"><?= $e($t('Content-Security-Policy per le pagine pubbliche (opzionale)')) ?></label>
  <input type="text" id="public_csp" name="public_csp" value="<?= $e($values['public_csp']) ?>" maxlength="2000" placeholder="<?= $e($t('es. {csp}', ['csp' => "default-src 'self' https:; img-src * data:; script-src 'self' 'unsafe-inline' https:"])) ?>">
  <p class="help"><?= $th('Di solito si lascia vuoto e si usa {a}Sicurezza del sito{/a}, che costruisce la regola da sola. Se scrivi qui una regola, vince su quella. L\'area admin ha sempre una CSP rigorosa.', ['a' => '<a href="' . $e($url('/admin/security')) . '">', '/a' => '</a>']) ?></p>
  </div>

  <div class="card">
  <h2 class="mt-0"><?= $e($t('Lingua del pannello')) ?></h2>
  <label for="panel_lang"><?= $e($t('Lingua')) ?></label>
  <select id="panel_lang" name="panel_lang"><?php foreach (\Aktora\I18n\PanelText::LANGUAGES as $k => $l): ?><option value="<?= $e($k) ?>" lang="<?= $e($k) ?>" <?= ($values['panel_lang'] ?? '') === $k ? 'selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?></select>
  <p class="help"><?= $e($t('Per chi non ha scelto una lingua nel proprio profilo, per le pagine di accesso e per le email agli indirizzi che non sono utenti. Il sito pubblico non cambia: le sue lingue sono in Strumenti → Multilingua.')) ?></p>
  </div>

  <div class="card">
  <h2 class="mt-0"><?= $e($t('Aspetto del pannello')) ?></h2>
  <p class="help"><?= $e($t('Il predefinito per gli utenti che non hanno scelto nel loro profilo e per le pagine di accesso.')) ?></p>
  <div class="field-row">
    <div><label for="panel_theme"><?= $e($t('Stile')) ?></label><select id="panel_theme" name="panel_theme"><?php foreach (\Aktora\Core\PanelTheme::THEMES as $k => $l): ?><option value="<?= $e($k) ?>" <?= ($values['panel_theme'] ?? '') === $k ? 'selected' : '' ?>><?= $e($t($l)) ?></option><?php endforeach; ?></select></div>
    <div><label for="panel_appearance"><?= $e($t('Aspetto')) ?></label><select id="panel_appearance" name="panel_appearance"><?php foreach (\Aktora\Core\PanelTheme::APPEARANCES as $k => $l): ?><option value="<?= $e($k) ?>" <?= ($values['panel_appearance'] ?? '') === $k ? 'selected' : '' ?>><?= $e($t($l)) ?><?= $k === 'auto' ? ' (' . $e($t('segue il computer')) . ')' : '' ?></option><?php endforeach; ?></select></div>
  </div>
  </div>

  <div class="card">
  <h2 class="mt-0"><?= $e($t('Immagini')) ?></h2>
  <div class="field-row">
    <div><label for="media_max_dimension"><?= $e($t('Lato massimo (pixel)')) ?></label>
      <input type="number" id="media_max_dimension" name="media_max_dimension" min="0" max="10000" step="1" value="<?= $e($values['media_max_dimension']) ?>">
      <p class="help"><?= $e($t('Le immagini più grandi vengono ridotte al caricamento (2560 va bene anche per schermi molto grandi). 0 = nessun limite.')) ?></p></div>
    <div><label for="media_quality"><?= $e($t('Qualità JPEG e WebP')) ?></label>
      <input type="number" id="media_quality" name="media_quality" min="50" max="95" step="1" value="<?= $e($values['media_quality']) ?>">
      <p class="help"><?= $e($t('Da 50 a 95: più basso = file più leggeri. 80–88 di solito non si distingue dall\'originale.')) ?></p></div>
  </div>
  <p class="help"><?= $e($t('Valgono per i caricamenti nuovi. Le foto vengono anche raddrizzate secondo i dati della fotocamera; le PNG sono compresse al massimo, senza perdita di qualità.')) ?></p>
  </div>

  <div class="card">
  <h2 class="mt-0"><?= $e($t('Email')) ?></h2>
  <div class="field-row">
    <div><label for="mail_from"><?= $e($t('Indirizzo mittente')) ?></label>
      <input type="email" id="mail_from" name="mail_from" value="<?= $e($values['mail_from']) ?>" placeholder="<?= $e($t('noreply@tuodominio.it')) ?>"></div>
    <div><label for="mail_from_name"><?= $e($t('Nome mittente (opzionale)')) ?></label>
      <input type="text" id="mail_from_name" name="mail_from_name" value="<?= $e($values['mail_from_name']) ?>" maxlength="100" placeholder="<?= $e($values['site_name']) ?>"></div>
  </div>
  <p class="help"><?= $e($t('Usa una casella esistente del tuo dominio: con l\'SMTP di solito deve coincidere con l\'utente SMTP.')) ?></p>

  <label class="check"><input type="checkbox" name="smtp_enabled" value="1" <?= $values['smtp_enabled'] === '1' ? 'checked' : '' ?>> <?= $e($t('Invia tramite server SMTP (consigliato)')) ?></label>
  <div class="field-row">
    <div><label for="smtp_host"><?= $e($t('Server SMTP')) ?></label><input type="text" id="smtp_host" name="smtp_host" value="<?= $e($values['smtp_host']) ?>" placeholder="smtp.ionos.it" autocomplete="off"></div>
    <div class="field-row">
      <div><label for="smtp_port"><?= $e($t('Porta')) ?></label><input type="number" id="smtp_port" name="smtp_port" value="<?= $e($values['smtp_port']) ?>" min="1" max="65535"></div>
      <div><label for="smtp_encryption"><?= $e($t('Cifratura')) ?></label>
        <select id="smtp_encryption" name="smtp_encryption">
          <option value="tls" <?= $values['smtp_encryption'] === 'tls' ? 'selected' : '' ?>><?= $e($t('STARTTLS (porta 587)')) ?></option>
          <option value="ssl" <?= $values['smtp_encryption'] === 'ssl' ? 'selected' : '' ?>><?= $e($t('SSL/TLS (porta 465)')) ?></option>
          <option value="none" <?= $values['smtp_encryption'] === 'none' ? 'selected' : '' ?>><?= $e($t('Nessuna (sconsigliato)')) ?></option>
        </select></div>
    </div>
  </div>
  <div class="field-row">
    <div><label for="smtp_username"><?= $e($t('Utente')) ?></label><input type="text" id="smtp_username" name="smtp_username" value="<?= $e($values['smtp_username']) ?>" autocomplete="off" placeholder="<?= $e($t('info@tuodominio.it')) ?>"></div>
    <div><label for="smtp_password"><?= $e($t('Password')) ?> <?= $values['smtp_password_set'] === '1' ? '<span class="badge badge-ok">' . $e($t('impostata')) . '</span>' : '' ?></label><input type="password" id="smtp_password" name="smtp_password" value="" autocomplete="new-password" placeholder="<?= $values['smtp_password_set'] === '1' ? $e($t('lascia vuoto per non cambiarla')) : '' ?>"></div>
  </div>
  <?php if ($values['smtp_password_set'] === '1'): ?><label class="check"><input type="checkbox" name="smtp_password_clear" value="1"> <?= $e($t('Rimuovi la password salvata')) ?></label><?php endif; ?>
  <p class="help"><?= $th('Ionos: server {code}, porta 587, STARTTLS, utente = indirizzo email completo. La password viene salvata cifrata. Dopo aver salvato usa "Invia email di prova".', ['code' => '<code>smtp.ionos.it</code>']) ?></p>
  </div>

  <div class="card">
  <h2 class="mt-0"><?= $e($t('Notifiche')) ?></h2>
  <label class="check"><input type="checkbox" name="notify_ai_proposals" value="1" <?= $values['notify_ai_proposals'] === '1' ? 'checked' : '' ?>> <?= $e($t('Avvisami via email quando un assistente AI propone o pubblica una modifica')) ?></label>
  <p class="help"><?= $e($t('Arriva quando l\'AI propone una modifica a una pagina pubblicata o a un frammento in uso, con il link al confronto. Se l\'AI può pubblicare, l\'email aspetta 10 minuti: se nel frattempo la modifica va online arriva invece un\'email che la conferma, con cosa è cambiato e come tornare indietro (anche per bozze pubblicate, redirect e programmazioni dell\'AI). Al massimo un\'email ogni 10 minuti per la stessa pagina, e 20 l\'ora in tutto.')) ?></p>
  <div class="field-row">
    <div><label for="notify_ai_to"><?= $e($t('Destinatari')) ?></label>
      <select id="notify_ai_to" name="notify_ai_to">
        <option value="approvers" <?= $values['notify_ai_to'] !== 'custom' ? 'selected' : '' ?>><?= $e($t('Tutti gli utenti che possono approvare (amministratori ed editor)')) ?></option>
        <option value="custom" <?= $values['notify_ai_to'] === 'custom' ? 'selected' : '' ?>><?= $e($t('Solo gli indirizzi indicati qui accanto')) ?></option>
      </select></div>
    <div><label for="notify_ai_emails"><?= $e($t('Indirizzi (separati da virgola)')) ?></label>
      <input type="text" id="notify_ai_emails" name="notify_ai_emails" value="<?= $e($values['notify_ai_emails']) ?>" placeholder="<?= $e($t('es. mauro@tuodominio.it')) ?>"></div>
  </div>
  <p class="help"><?= $e($t('Usa le impostazioni email qui sopra: prova prima l\'invio con "Invia email di prova".')) ?></p>
  </div>

  <div class="card">
  <h2 class="mt-0">Cloudflare Turnstile</h2>
  <div class="field-row">
    <div><label for="turnstile_site_key">Site key</label><input type="text" id="turnstile_site_key" name="turnstile_site_key" value="<?= $e($values['turnstile_site_key']) ?>" autocomplete="off"></div>
    <div><label for="turnstile_secret">Secret key <?= $values['turnstile_secret_set'] === '1' ? '<span class="badge badge-ok">' . $e($t('impostata')) . '</span>' : '' ?></label><input type="password" id="turnstile_secret" name="turnstile_secret" value="" autocomplete="new-password" placeholder="<?= $values['turnstile_secret_set'] === '1' ? $e($t('lascia vuoto per non cambiarla')) : '' ?>"></div>
  </div>
  <label class="check"><input type="checkbox" name="turnstile_on_login" value="1" <?= $values['turnstile_on_login'] === '1' ? 'checked' : '' ?>> <?= $e($t('Richiedi Turnstile anche sul login admin')) ?></label>
  <?php if ($values['turnstile_secret_set'] === '1'): ?><label class="check"><input type="checkbox" name="turnstile_clear" value="1"> <?= $e($t('Rimuovi la secret salvata')) ?></label><?php endif; ?>
  <p class="help"><?= $e($t('Le chiavi si creano su dash.cloudflare.com → Turnstile. La secret viene salvata cifrata.')) ?></p>
  </div>

  <?php if (!empty($loginLinkAvailable)): ?>
  <div class="card">
  <h2 class="mt-0"><?= $e($t('Accesso con un link via email')) ?></h2>
  <label class="check"><input type="checkbox" name="login_link_enabled" value="1" <?= ($values['login_link_enabled'] ?? '0') === '1' ? 'checked' : '' ?>> <?= $e($t('Permetti di entrare con un link via email al posto della password')) ?></label>
  <p class="help"><?= $e($t('Nella pagina di accesso compare "Accedi con un link via email". Il link vale 15 minuti, una volta sola e solo nel browser in cui è stato chiesto; l\'email contiene anche un codice di 6 cifre per chi la legge su un altro dispositivo. La verifica in due passaggi resta. Gli amministratori non possono usarlo: entrano con la passkey.')) ?></p>
  </div>
  <?php endif; ?>

  <div class="card">
  <h2 class="mt-0"><?= $e($t('Istruzioni per l\'AI')) ?></h2>
  <p class="help"><?= $e($t('La guida per gli assistenti AI (regole di {brand}, stile, frammenti, moduli) e le regole di questo sito.', ['brand' => \Aktora\Core\Brand::NAME])) ?></p>
  <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/ai-guide')) ?>"><?= $e($t('Apri le istruzioni per l\'AI')) ?></a>
  </div>

  <div class="card">
  <h2 class="mt-0"><?= $e($t('Accesso con Google')) ?></h2>
  <div class="field-row">
    <div><label for="google_client_id">Client ID</label><input type="text" id="google_client_id" name="google_client_id" value="<?= $e($values['google_client_id']) ?>" autocomplete="off" placeholder="…apps.googleusercontent.com" class="mono"></div>
    <div><label for="google_client_secret">Client secret <?= $values['google_secret_set'] === '1' ? '<span class="badge badge-ok">' . $e($t('impostato')) . '</span>' : '' ?></label><input type="password" id="google_client_secret" name="google_client_secret" value="" autocomplete="new-password" placeholder="<?= $values['google_secret_set'] === '1' ? $e($t('lascia vuoto per non cambiarlo')) : '' ?>"></div>
  </div>
  <?php if ($values['google_secret_set'] === '1'): ?><label class="check"><input type="checkbox" name="google_secret_clear" value="1"> <?= $e($t('Rimuovi il secret salvato (l\'accesso con Google si spegne)')) ?></label><?php endif; ?>
  <p class="help"><?= $th('In {b}console.cloud.google.com{/b} → API e servizi → Credenziali → Crea credenziali → ID client OAuth → "Applicazione web". In "URI di reindirizzamento autorizzati" inserisci {uri}.', ['b' => '<strong>', '/b' => '</strong>', 'uri' => $googleRedirect !== '' ? '<code>' . $e($googleRedirect) . '</code>' : $e($t('l\'indirizzo che compare qui dopo aver impostato l\'indirizzo pubblico del sito'))]) ?>
    <?= $e($t('Con Client ID e secret salvati compare "Accedi con Google" nella pagina di accesso; ogni utente collega il proprio account dal profilo (o dall\'invito). Il secret viene salvato cifrato.')) ?></p>
  </div>
  </div>
  <div class="actions"><button class="btn" type="submit"><?= $e($t('Salva')) ?></button></div>
</form>
<div class="flow">
<form method="post" action="<?= $e($url('/admin/settings/test-email')) ?>" class="card">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <strong><?= $e($t('Prova l\'invio email')) ?></strong>
  <p class="muted"><?= $e($t('Invia un\'email di prova al tuo indirizzo ({email}) con le impostazioni salvate.', ['email' => (string)($user['email'] ?? '')])) ?></p>
  <button class="btn btn-ghost btn-sm" type="submit"><?= $e($t('Invia email di prova')) ?></button>
</form>
<?php $panelUrl ??= ''; $panelCheckLink ??= ''; $panelDisabledByConfig ??= false; $panelInsecure ??= false; ?>
<div class="card" id="pannello">
  <h2 class="mt-0"><?= $e($t('Indirizzo del pannello')) ?></h2>
  <?php if ($panelInsecure): ?><div class="flash flash-warn"><?= $e($t('Il pannello è aperto in http. Senza https il browser non separa le pagine del sito dal pannello: il JavaScript di una pagina può leggere il pannello di chi è collegato. Attiva https prima di tutto.')) ?></div><?php endif; ?>
  <?php if ($panelUrl !== ''): ?>
    <p><?= $th('Il pannello è su {panel}: le pagine del sito non possono raggiungerlo. L\'indirizzo del sito con {admin} porta qui.', ['panel' => '<strong class="mono">' . $e($panelUrl) . '/admin</strong>', 'admin' => '<code>/admin</code>']) ?></p>
    <form method="post" action="<?= $e($url('/admin/settings/panel-address/off')) ?>">
      <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
      <button class="btn btn-ghost btn-sm" type="submit" data-confirm="<?= $e($t('Conferma: pannello di nuovo su /admin')) ?>"><?= $e($t('Riporta il pannello sull\'indirizzo del sito')) ?></button>
    </form>
  <?php else: ?>
    <p class="help"><?= $th('Per la massima sicurezza il pannello può avere un indirizzo suo, per esempio {example}: così il codice delle pagine del sito non può mai raggiungerlo. Prima crea il sottodominio nel tuo hosting e fallo puntare alla {b}stessa cartella{/b} del sito, con il certificato https.', ['example' => '<span class="mono">' . $e($t('https://gestione.tuosito.it')) . '</span>', 'b' => '<strong>', '/b' => '</strong>']) ?></p>
    <?php if ($panelDisabledByConfig): ?><div class="flash flash-warn"><?= $th('In config.php c\'è {code}: il pannello resta su /admin finché non lo togli.', ['code' => '<code>panel_url_disabled</code>']) ?></div><?php endif; ?>
    <?php if ($panelCheckLink !== ''): ?>
      <div class="flash flash-update"><div class="flash-text"><?= $e($t('Ultimo passo: apri questo link (vale 30 minuti). Se si apre il sito giusto, conferma lì:')) ?> <br><a class="mono" href="<?= $e($panelCheckLink) ?>" rel="noopener"><?= $e($panelCheckLink) ?></a></div></div>
    <?php endif; ?>
    <form method="post" action="<?= $e($url('/admin/settings/panel-address')) ?>" class="inline mt-s">
      <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
      <label for="panel_url" class="sr-only"><?= $e($t('Nuovo indirizzo del pannello')) ?></label>
      <input class="grow mono" type="url" id="panel_url" name="panel_url" placeholder="<?= $e($t('https://gestione.tuosito.it')) ?>" required>
      <button class="btn btn-sm" type="submit"><?= $e($t('Prepara')) ?></button>
    </form>
    <p class="help mt-s"><?= $th('Niente cambia finché non confermi dal nuovo indirizzo: se non arriva al sito, il pannello resta qui. Dopo il passaggio entrerai di nuovo e aggiungerai una passkey per il nuovo indirizzo. In caso di problemi, {code} in config.php riporta il pannello su /admin.', ['code' => '<code>\'panel_url_disabled\' =&gt; true</code>']) ?></p>
  <?php endif; ?>
</div>
<div class="card">
  <strong><?= $e($t('Configurazione avanzata')) ?></strong>
  <p class="muted"><?= $th('Timeout sessione, tentativi di login, proxy fidati (Cloudflare) e limite upload si impostano in {code}.', ['code' => '<code>config/config.php</code>']) ?></p>
</div>
</div>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
