<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Impostazioni'; $currentPath = '/admin/settings'; ob_start(); ?>
<h1>Impostazioni</h1>
<?php if (!empty($errors)): ?><div class="errors"><ul><?php foreach ($errors as $er): ?><li><?= $e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<form method="post" action="<?= $e($url('/admin/settings')) ?>">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <div class="flow">
  <div class="card">
  <h2 class="mt-0">Sito</h2>
  <label for="site_name">Nome del sito</label>
  <input type="text" id="site_name" name="site_name" value="<?= $e($values['site_name']) ?>" required maxlength="100">
  <label for="site_url">Indirizzo pubblico del sito</label>
  <input type="text" id="site_url" name="site_url" value="<?= $e($values['site_url'] ?? '') ?>" placeholder="https://www.tuodominio.it">
  <p class="help">Usato per sitemap.xml, robots.txt e i tag hreflang delle pagine tradotte. Se sposti il sito su un altro dominio usa il <a href="<?= $e($url('/admin/domain')) ?>">cambio di dominio guidato</a>: sistema anche link, connessioni e passkey.</p>
  <label for="home_slug">Pagina home (slug)</label>
  <input type="text" id="home_slug" name="home_slug" value="<?= $e($values['home_slug']) ?>" list="slugs" required>
  <datalist id="slugs"><?php foreach ($pages as $p): ?><option value="<?= $e($p['slug']) ?>"><?php endforeach; ?></datalist>
  <p class="help">La pagina mostrata all'indirizzo principale del sito. Se cambi lo slug di questa pagina, qui si aggiorna da solo.</p>
  <label for="timezone">Fuso orario</label>
  <select id="timezone" name="timezone">
    <?php foreach (\DateTimeZone::listIdentifiers() as $tz): ?><option value="<?= $e($tz) ?>" <?= $tz === ($values['timezone'] ?? '') ? 'selected' : '' ?>><?= $e($tz) ?></option><?php endforeach; ?>
  </select>
  <p class="help">Le date del pannello e le pubblicazioni programmate seguono questo fuso (ora legale compresa).</p>
  <label for="public_csp">Content-Security-Policy per le pagine pubbliche (opzionale)</label>
  <input type="text" id="public_csp" name="public_csp" value="<?= $e($values['public_csp']) ?>" maxlength="2000" placeholder="es. default-src 'self' https:; img-src * data:; script-src 'self' 'unsafe-inline' https:">
  <p class="help">Di solito si lascia vuoto e si usa <a href="<?= $e($url('/admin/security')) ?>">Sicurezza del sito</a>, che costruisce la regola da sola. Se scrivi qui una regola, vince su quella. L'area admin ha sempre una CSP rigorosa.</p>
  </div>

  <div class="card">
  <h2 class="mt-0">Aspetto del pannello</h2>
  <p class="help">Il predefinito per gli utenti che non hanno scelto nel loro profilo e per le pagine di accesso.</p>
  <div class="field-row">
    <div><label for="panel_theme">Stile</label><select id="panel_theme" name="panel_theme"><?php foreach (\Aktora\Core\PanelTheme::THEMES as $k => $l): ?><option value="<?= $e($k) ?>" <?= ($values['panel_theme'] ?? '') === $k ? 'selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?></select></div>
    <div><label for="panel_appearance">Aspetto</label><select id="panel_appearance" name="panel_appearance"><?php foreach (\Aktora\Core\PanelTheme::APPEARANCES as $k => $l): ?><option value="<?= $e($k) ?>" <?= ($values['panel_appearance'] ?? '') === $k ? 'selected' : '' ?>><?= $e($l) ?><?= $k === 'auto' ? ' (segue il computer)' : '' ?></option><?php endforeach; ?></select></div>
  </div>
  </div>

  <div class="card">
  <h2 class="mt-0">Immagini</h2>
  <div class="field-row">
    <div><label for="media_max_dimension">Lato massimo (pixel)</label>
      <input type="number" id="media_max_dimension" name="media_max_dimension" min="0" max="10000" step="1" value="<?= $e($values['media_max_dimension']) ?>">
      <p class="help">Le immagini più grandi vengono ridotte al caricamento (2560 va bene anche per schermi molto grandi). 0 = nessun limite.</p></div>
    <div><label for="media_quality">Qualità JPEG e WebP</label>
      <input type="number" id="media_quality" name="media_quality" min="50" max="95" step="1" value="<?= $e($values['media_quality']) ?>">
      <p class="help">Da 50 a 95: più basso = file più leggeri. 80–88 di solito non si distingue dall'originale.</p></div>
  </div>
  <p class="help">Valgono per i caricamenti nuovi. Le foto vengono anche raddrizzate secondo i dati della fotocamera; le PNG sono compresse al massimo, senza perdita di qualità.</p>
  </div>

  <div class="card">
  <h2 class="mt-0">Email</h2>
  <div class="field-row">
    <div><label for="mail_from">Indirizzo mittente</label>
      <input type="email" id="mail_from" name="mail_from" value="<?= $e($values['mail_from']) ?>" placeholder="noreply@tuodominio.it"></div>
    <div><label for="mail_from_name">Nome mittente (opzionale)</label>
      <input type="text" id="mail_from_name" name="mail_from_name" value="<?= $e($values['mail_from_name']) ?>" maxlength="100" placeholder="<?= $e($values['site_name']) ?>"></div>
  </div>
  <p class="help">Usa una casella esistente del tuo dominio: con l'SMTP di solito deve coincidere con l'utente SMTP.</p>

  <label class="check"><input type="checkbox" name="smtp_enabled" value="1" <?= $values['smtp_enabled'] === '1' ? 'checked' : '' ?>> Invia tramite server SMTP (consigliato)</label>
  <div class="field-row">
    <div><label for="smtp_host">Server SMTP</label><input type="text" id="smtp_host" name="smtp_host" value="<?= $e($values['smtp_host']) ?>" placeholder="smtp.ionos.it" autocomplete="off"></div>
    <div class="field-row">
      <div><label for="smtp_port">Porta</label><input type="number" id="smtp_port" name="smtp_port" value="<?= $e($values['smtp_port']) ?>" min="1" max="65535"></div>
      <div><label for="smtp_encryption">Cifratura</label>
        <select id="smtp_encryption" name="smtp_encryption">
          <option value="tls" <?= $values['smtp_encryption'] === 'tls' ? 'selected' : '' ?>>STARTTLS (porta 587)</option>
          <option value="ssl" <?= $values['smtp_encryption'] === 'ssl' ? 'selected' : '' ?>>SSL/TLS (porta 465)</option>
          <option value="none" <?= $values['smtp_encryption'] === 'none' ? 'selected' : '' ?>>Nessuna (sconsigliato)</option>
        </select></div>
    </div>
  </div>
  <div class="field-row">
    <div><label for="smtp_username">Utente</label><input type="text" id="smtp_username" name="smtp_username" value="<?= $e($values['smtp_username']) ?>" autocomplete="off" placeholder="info@tuodominio.it"></div>
    <div><label for="smtp_password">Password <?= $values['smtp_password_set'] === '1' ? '<span class="badge badge-ok">impostata</span>' : '' ?></label><input type="password" id="smtp_password" name="smtp_password" value="" autocomplete="new-password" placeholder="<?= $values['smtp_password_set'] === '1' ? 'lascia vuoto per non cambiarla' : '' ?>"></div>
  </div>
  <?php if ($values['smtp_password_set'] === '1'): ?><label class="check"><input type="checkbox" name="smtp_password_clear" value="1"> Rimuovi la password salvata</label><?php endif; ?>
  <p class="help">Ionos: server <code>smtp.ionos.it</code>, porta 587, STARTTLS, utente = indirizzo email completo. La password viene salvata cifrata. Dopo aver salvato usa "Invia email di prova".</p>
  </div>

  <div class="card">
  <h2 class="mt-0">Notifiche</h2>
  <label class="check"><input type="checkbox" name="notify_ai_proposals" value="1" <?= $values['notify_ai_proposals'] === '1' ? 'checked' : '' ?>> Avvisami via email quando un assistente AI propone una modifica</label>
  <p class="help">Arriva quando l'AI modifica una pagina pubblicata o un frammento in uso: la modifica resta una proposta e l'email porta direttamente al confronto. Al massimo un'email ogni 10 minuti per la stessa pagina, e 20 l'ora in tutto.</p>
  <div class="field-row">
    <div><label for="notify_ai_to">Destinatari</label>
      <select id="notify_ai_to" name="notify_ai_to">
        <option value="approvers" <?= $values['notify_ai_to'] !== 'custom' ? 'selected' : '' ?>>Tutti gli utenti che possono approvare (amministratori ed editor)</option>
        <option value="custom" <?= $values['notify_ai_to'] === 'custom' ? 'selected' : '' ?>>Solo gli indirizzi indicati qui accanto</option>
      </select></div>
    <div><label for="notify_ai_emails">Indirizzi (separati da virgola)</label>
      <input type="text" id="notify_ai_emails" name="notify_ai_emails" value="<?= $e($values['notify_ai_emails']) ?>" placeholder="es. mauro@tuodominio.it"></div>
  </div>
  <p class="help">Usa le impostazioni email qui sopra: prova prima l'invio con "Invia email di prova".</p>
  </div>

  <div class="card">
  <h2 class="mt-0">Cloudflare Turnstile</h2>
  <div class="field-row">
    <div><label for="turnstile_site_key">Site key</label><input type="text" id="turnstile_site_key" name="turnstile_site_key" value="<?= $e($values['turnstile_site_key']) ?>" autocomplete="off"></div>
    <div><label for="turnstile_secret">Secret key <?= $values['turnstile_secret_set'] === '1' ? '<span class="badge badge-ok">impostata</span>' : '' ?></label><input type="password" id="turnstile_secret" name="turnstile_secret" value="" autocomplete="new-password" placeholder="<?= $values['turnstile_secret_set'] === '1' ? 'lascia vuoto per non cambiarla' : '' ?>"></div>
  </div>
  <label class="check"><input type="checkbox" name="turnstile_on_login" value="1" <?= $values['turnstile_on_login'] === '1' ? 'checked' : '' ?>> Richiedi Turnstile anche sul login admin</label>
  <?php if ($values['turnstile_secret_set'] === '1'): ?><label class="check"><input type="checkbox" name="turnstile_clear" value="1"> Rimuovi la secret salvata</label><?php endif; ?>
  <p class="help">Le chiavi si creano su dash.cloudflare.com → Turnstile. La secret viene salvata cifrata.</p>
  </div>

  <?php if (!empty($loginLinkAvailable)): ?>
  <div class="card">
  <h2 class="mt-0">Accesso con un link via email</h2>
  <label class="check"><input type="checkbox" name="login_link_enabled" value="1" <?= ($values['login_link_enabled'] ?? '0') === '1' ? 'checked' : '' ?>> Permetti di entrare con un link via email al posto della password</label>
  <p class="help">Nella pagina di accesso compare "Accedi con un link via email". Il link vale 15 minuti, una volta sola e solo nel browser in cui è stato chiesto; l'email contiene anche un codice di 6 cifre per chi la legge su un altro dispositivo. La verifica in due passaggi resta. Gli amministratori non possono usarlo: entrano con la passkey.</p>
  </div>
  <?php endif; ?>

  <div class="card">
  <h2 class="mt-0">Istruzioni per l'AI</h2>
  <p class="help">La guida per gli assistenti AI (regole di <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?>, stile, frammenti, moduli) e le regole di questo sito.</p>
  <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/ai-guide')) ?>">Apri le istruzioni per l'AI</a>
  </div>

  <div class="card">
  <h2 class="mt-0">Accesso con Google</h2>
  <div class="field-row">
    <div><label for="google_client_id">Client ID</label><input type="text" id="google_client_id" name="google_client_id" value="<?= $e($values['google_client_id']) ?>" autocomplete="off" placeholder="…apps.googleusercontent.com" class="mono"></div>
    <div><label for="google_client_secret">Client secret <?= $values['google_secret_set'] === '1' ? '<span class="badge badge-ok">impostato</span>' : '' ?></label><input type="password" id="google_client_secret" name="google_client_secret" value="" autocomplete="new-password" placeholder="<?= $values['google_secret_set'] === '1' ? 'lascia vuoto per non cambiarlo' : '' ?>"></div>
  </div>
  <?php if ($values['google_secret_set'] === '1'): ?><label class="check"><input type="checkbox" name="google_secret_clear" value="1"> Rimuovi il secret salvato (l'accesso con Google si spegne)</label><?php endif; ?>
  <p class="help">In <strong>console.cloud.google.com</strong> → API e servizi → Credenziali → Crea credenziali → ID client OAuth → "Applicazione web". In "URI di reindirizzamento autorizzati" inserisci
    <?php if ($googleRedirect !== ''): ?><code><?= $e($googleRedirect) ?></code><?php else: ?>l'indirizzo che compare qui dopo aver impostato l'indirizzo pubblico del sito<?php endif; ?>.
    Con Client ID e secret salvati compare "Accedi con Google" nella pagina di accesso; ogni utente collega il proprio account dal profilo (o dall'invito). Il secret viene salvato cifrato.</p>
  </div>
  </div>
  <div class="actions"><button class="btn" type="submit">Salva</button></div>
</form>
<div class="flow">
<form method="post" action="<?= $e($url('/admin/settings/test-email')) ?>" class="card">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <strong>Prova l'invio email</strong>
  <p class="muted">Invia un'email di prova al tuo indirizzo (<?= $e($user['email'] ?? '') ?>) con le impostazioni salvate.</p>
  <button class="btn btn-ghost btn-sm" type="submit">Invia email di prova</button>
</form>
<?php $panelUrl ??= ''; $panelCheckLink ??= ''; $panelDisabledByConfig ??= false; $panelInsecure ??= false; ?>
<div class="card" id="pannello">
  <h2 class="mt-0">Indirizzo del pannello</h2>
  <?php if ($panelInsecure): ?><div class="flash flash-warn">Il pannello è aperto in http. Senza https il browser non separa le pagine del sito dal pannello: il JavaScript di una pagina può leggere il pannello di chi è collegato. Attiva https prima di tutto.</div><?php endif; ?>
  <?php if ($panelUrl !== ''): ?>
    <p>Il pannello è su <strong class="mono"><?= $e($panelUrl) ?>/admin</strong>: le pagine del sito non possono raggiungerlo. L'indirizzo del sito con <code>/admin</code> porta qui.</p>
    <form method="post" action="<?= $e($url('/admin/settings/panel-address/off')) ?>">
      <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
      <button class="btn btn-ghost btn-sm" type="submit" data-confirm="Conferma: pannello di nuovo su /admin">Riporta il pannello sull'indirizzo del sito</button>
    </form>
  <?php else: ?>
    <p class="help">Per la massima sicurezza il pannello può avere un indirizzo suo, per esempio <span class="mono">https://gestione.tuosito.it</span>: così il codice delle pagine del sito non può mai raggiungerlo. Prima crea il sottodominio nel tuo hosting e fallo puntare alla <strong>stessa cartella</strong> del sito, con il certificato https.</p>
    <?php if ($panelDisabledByConfig): ?><div class="flash flash-warn">In config.php c'è <code>panel_url_disabled</code>: il pannello resta su /admin finché non lo togli.</div><?php endif; ?>
    <?php if ($panelCheckLink !== ''): ?>
      <div class="flash flash-update"><div class="flash-text">Ultimo passo: apri questo link (vale 30 minuti). Se si apre il sito giusto, conferma lì: <br><a class="mono" href="<?= $e($panelCheckLink) ?>" rel="noopener"><?= $e($panelCheckLink) ?></a></div></div>
    <?php endif; ?>
    <form method="post" action="<?= $e($url('/admin/settings/panel-address')) ?>" class="inline mt-s">
      <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
      <label for="panel_url" class="sr-only">Nuovo indirizzo del pannello</label>
      <input class="grow mono" type="url" id="panel_url" name="panel_url" placeholder="https://gestione.tuosito.it" required>
      <button class="btn btn-sm" type="submit">Prepara</button>
    </form>
    <p class="help mt-s">Niente cambia finché non confermi dal nuovo indirizzo: se non arriva al sito, il pannello resta qui. Dopo il passaggio entrerai di nuovo e aggiungerai una passkey per il nuovo indirizzo. In caso di problemi, <code>'panel_url_disabled' =&gt; true</code> in config.php riporta il pannello su /admin.</p>
  <?php endif; ?>
</div>
<div class="card">
  <strong>Configurazione avanzata</strong>
  <p class="muted">Timeout sessione, tentativi di login, proxy fidati (Cloudflare) e limite upload si impostano in <code>config/config.php</code>.</p>
</div>
</div>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
