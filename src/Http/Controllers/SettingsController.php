<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\Core\SiteTime;
use Aktora\Forms\Mailer;
use Aktora\I18n\PanelText;
use Aktora\Media\MediaService;
use Aktora\Notify\Email;
use Aktora\Notify\ProposalNotifier;
use Aktora\Pages\PageRepository;

final class SettingsController extends BaseController
{
    /** @param array<string,string> $params */
    public function show(Request $request, array $params): Response
    {
        $checkLink = $this->app->session()->get('panel_check_link');
        $this->app->session()->remove('panel_check_link');
        return $this->render('admin/settings', [
            'values' => $this->values(), 'googleRedirect' => $this->app->googleLogin()->redirectUri(), 'loginLinkAvailable' => $this->app->loginLink()->available(),
            'pages' => $this->app->pages()->all(),
            'panelUrl' => $this->app->panelAddress()->url(),
            'panelDisabledByConfig' => !empty($this->app->config()['panel_url_disabled']),
            'panelCheckLink' => is_string($checkLink) ? $checkLink : '',
            'panelInsecure' => !$request->secure,
        ]);
    }

    /** @return array<string,string> */
    private function values(): array
    {
        $s = $this->app->settings();
        return [
            'site_name' => $s->get('site_name', \Aktora\Core\Brand::NAME),
            'site_url' => $s->get('site_url', ''),
            'home_slug' => $s->get('home_slug', 'home'),
            'timezone' => $s->get('timezone', SiteTime::DEFAULT_ZONE),
            'public_csp' => $s->get('public_csp', ''),
            'panel_theme' => \Aktora\Core\PanelTheme::theme($s->get('panel_theme', \Aktora\Core\PanelTheme::DEFAULT_THEME)),
            'panel_appearance' => \Aktora\Core\PanelTheme::appearance($s->get('panel_appearance', \Aktora\Core\PanelTheme::DEFAULT_APPEARANCE)),
            'panel_lang' => $s->get('panel_lang', \Aktora\I18n\PanelText::DEFAULT),
            'mail_from' => $s->get('mail_from', ''),
            'mail_from_name' => $s->get('mail_from_name', ''),
            'smtp_enabled' => $s->get('smtp_enabled', '0'),
            'smtp_host' => $s->get('smtp_host', ''),
            'smtp_port' => $s->get('smtp_port', '587'),
            'smtp_encryption' => $s->get('smtp_encryption', 'tls'),
            'smtp_username' => $s->get('smtp_username', ''),
            'smtp_password_set' => $this->app->decryptSetting('smtp_password') !== '' ? '1' : '0',
            'turnstile_site_key' => $s->get('turnstile_site_key', ''),
            'turnstile_secret_set' => $this->app->turnstileSecret() !== '' ? '1' : '0',
            'turnstile_on_login' => $s->get('turnstile_on_login', '0'),
            'google_client_id' => $s->get('google_client_id', ''),
            'google_secret_set' => $this->app->decryptSetting('google_client_secret') !== '' ? '1' : '0',
            'notify_ai_proposals' => $s->get('notify_ai_proposals', '0'),
            'login_link_enabled' => $s->get('login_link_enabled', '0'),
            'notify_ai_to' => $s->get('notify_ai_to', 'approvers'),
            'notify_ai_emails' => $s->get('notify_ai_emails', ''),
            'media_max_dimension' => $s->get('media_max_dimension', (string)MediaService::DEFAULT_MAX_DIMENSION),
            'media_quality' => $s->get('media_quality', (string)MediaService::DEFAULT_QUALITY),
        ];
    }

    /** @param array<string,string> $params */
    public function save(Request $request, array $params): Response
    {
        $v = [
            'site_name' => mb_substr(trim($request->postString('site_name')), 0, 100),
            'site_url' => rtrim(trim($request->postString('site_url')), '/'),
            'home_slug' => PageRepository::normalizeSlug($request->postString('home_slug', 'home')),
            'timezone' => $request->postString('timezone', SiteTime::DEFAULT_ZONE),
            'public_csp' => mb_substr(trim(str_replace(["\r", "\n"], ' ', $request->postString('public_csp'))), 0, 2000),
            'panel_theme' => \Aktora\Core\PanelTheme::theme($request->postString('panel_theme')),
            'panel_appearance' => \Aktora\Core\PanelTheme::appearance($request->postString('panel_appearance')),
            'panel_lang' => \Aktora\I18n\PanelText::isLanguage($request->postString('panel_lang')) ? $request->postString('panel_lang') : \Aktora\I18n\PanelText::DEFAULT,
            'mail_from' => mb_strtolower(trim($request->postString('mail_from'))),
            'mail_from_name' => mb_substr(trim(str_replace(["\r", "\n"], ' ', $request->postString('mail_from_name'))), 0, 100),
            'smtp_enabled' => $request->postString('smtp_enabled') === '1' ? '1' : '0',
            'smtp_host' => mb_strtolower(trim($request->postString('smtp_host'))),
            'smtp_port' => trim($request->postString('smtp_port', '587')),
            'smtp_encryption' => $request->postString('smtp_encryption', 'tls'),
            'smtp_username' => trim($request->postString('smtp_username')),
            'turnstile_site_key' => trim($request->postString('turnstile_site_key')),
            'turnstile_on_login' => $request->postString('turnstile_on_login') === '1' ? '1' : '0',
            'google_client_id' => trim($request->postString('google_client_id')),
            'notify_ai_proposals' => $request->postString('notify_ai_proposals') === '1' ? '1' : '0',
            'notify_ai_to' => $request->postString('notify_ai_to') === 'custom' ? 'custom' : 'approvers',
            'notify_ai_emails' => implode(', ', ProposalNotifier::parseEmails($request->postString('notify_ai_emails'))),
            'media_max_dimension' => trim($request->postString('media_max_dimension', (string)MediaService::DEFAULT_MAX_DIMENSION)),
            'media_quality' => trim($request->postString('media_quality', (string)MediaService::DEFAULT_QUALITY)),
        ];
        $smtpPassword = $request->postString('smtp_password');
        $turnstileSecret = trim($request->postString('turnstile_secret'));
        $googleSecret = trim($request->postString('google_client_secret'));

        $errors = [];
        if ($v['site_name'] === '') {
            $errors[] = PanelText::t('Il nome del sito è obbligatorio.');
        }
        if (!PageRepository::isValidSlug($v['home_slug'])) {
            $errors[] = PanelText::t('Slug della home non valido.');
        }
        if (!SiteTime::isValidZone($v['timezone'])) {
            $errors[] = PanelText::t('Fuso orario non valido.');
        }
        if (!ctype_digit($v['media_max_dimension']) || ((int)$v['media_max_dimension'] !== 0 && ((int)$v['media_max_dimension'] < 320 || (int)$v['media_max_dimension'] > 10000))) {
            $errors[] = PanelText::t('Lato massimo delle immagini non valido: 0 (nessun limite) oppure da 320 a 10000 pixel.');
        }
        if (!ctype_digit($v['media_quality']) || (int)$v['media_quality'] < 50 || (int)$v['media_quality'] > 95) {
            $errors[] = PanelText::t('Qualità delle immagini non valida: da 50 a 95.');
        }
        if ($errors === []) {
            $v['media_max_dimension'] = (string)(int)$v['media_max_dimension'];
            $v['media_quality'] = (string)(int)$v['media_quality'];
        }
        if ($v['public_csp'] !== '' && preg_match('/^[\x20-\x7E]+$/', $v['public_csp']) !== 1) {
            $errors[] = PanelText::t('La CSP contiene caratteri non validi.');
        }
        if (
            $v['site_url'] !== '' && (preg_match('#^https?://[A-Za-z0-9.\-]*[A-Za-z0-9][A-Za-z0-9.\-]*(:(\d{1,5}))?(/[A-Za-z0-9._~\-/]*)?\z#', $v['site_url'], $m) !== 1
            || (isset($m[2]) && $m[2] !== '' && ((int)$m[2] < 1 || (int)$m[2] > 65535)))
        ) {
            $errors[] = PanelText::t('Indirizzo del sito non valido (es. https://www.tuodominio.it).');
        }
        if ($v['mail_from'] !== '' && filter_var($v['mail_from'], FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = PanelText::t('Indirizzo mittente non valido.');
        }
        if ($v['smtp_enabled'] === '1' || $v['smtp_host'] !== '') {
            if (preg_match('/^(?=.{1,253}$)[a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?)*$/', $v['smtp_host']) !== 1) {
                $errors[] = PanelText::t('Server SMTP non valido (es. smtp.ionos.it).');
            }
            if (!ctype_digit($v['smtp_port']) || (int)$v['smtp_port'] < 1 || (int)$v['smtp_port'] > 65535) {
                $errors[] = PanelText::t('Porta SMTP non valida.');
            }
            if (!in_array($v['smtp_encryption'], Mailer::ENCRYPTIONS, true)) {
                $errors[] = PanelText::t('Tipo di cifratura SMTP non valido.');
            }
            if (mb_strlen($v['smtp_username']) > 191 || strlen($smtpPassword) > 500) {
                $errors[] = PanelText::t('Credenziali SMTP troppo lunghe.');
            }
            if ($v['smtp_enabled'] === '1' && $v['mail_from'] === '') {
                $errors[] = PanelText::t('Con l\'SMTP serve un indirizzo mittente (di solito lo stesso utente SMTP).');
            }
        }
        foreach ([$v['turnstile_site_key'], $turnstileSecret] as $k) {
            if ($k !== '' && preg_match('/^[A-Za-z0-9_\-]{10,100}$/', $k) !== 1) {
                $errors[] = PanelText::t('Chiave Turnstile non valida.');
                break;
            }
        }
        if ($v['turnstile_on_login'] === '1' && ($v['turnstile_site_key'] === '' || ($turnstileSecret === '' && $this->app->turnstileSecret() === ''))) {
            $errors[] = PanelText::t('Per attivare Turnstile sul login servono site key e secret.');
        }
        if ($v['google_client_id'] !== '' && !\Aktora\Auth\GoogleLogin::validClientId($v['google_client_id'])) {
            $errors[] = PanelText::t('Client ID di Google non valido: è un indirizzo che finisce con .apps.googleusercontent.com.');
        }
        if ($googleSecret !== '' && preg_match('/^[A-Za-z0-9_\-]{10,100}$/', $googleSecret) !== 1) {
            $errors[] = PanelText::t('Client secret di Google non valido.');
        }
        if ($v['notify_ai_proposals'] === '1' && $v['notify_ai_to'] === 'custom' && $v['notify_ai_emails'] === '') {
            $errors[] = PanelText::t('Per le notifiche ad indirizzi scelti serve almeno un indirizzo email valido.');
        }
        if ($errors) {
            $current = $this->values();
            return $this->render('admin/settings', [
                'values' => array_merge($current, $v), 'googleRedirect' => $this->app->googleLogin()->redirectUri(), 'loginLinkAvailable' => $this->app->loginLink()->available(),
                'pages' => $this->app->pages()->all(),
                'errors' => $errors,
            ], 422);
        }

        $s = $this->app->settings();
        $qualityChanged = $s->get('media_quality', (string)MediaService::DEFAULT_QUALITY) !== $v['media_quality'];
        foreach ($v as $key => $value) {
            $s->set($key, $value);
        }
        // Shown only when it can work (mail server and site address): a save without the box leaves it as it was.
        if ($this->app->loginLink()->available()) {
            $was = $s->get('login_link_enabled', '0');
            $now = $request->postString('login_link_enabled') === '1' ? '1' : '0';
            if ($was !== $now) {
                $s->set('login_link_enabled', $now);
                $this->audit($request, $now === '1' ? 'settings.login_link_enabled' : 'settings.login_link_disabled', 'settings', 'login_link');
            }
        }
        if ($qualityChanged) {
            // The reduced copies were made with the old quality: made again when asked for, under new addresses.
            $this->app->mediaVariants()->clear();
            $this->app->pageCache()->clear();
        }
        if ($request->postString('smtp_password_clear') === '1') {
            $s->set('smtp_password', '');
        } elseif ($smtpPassword !== '') {
            $s->set('smtp_password', $this->app->crypto()->encrypt($smtpPassword));
        }
        if ($request->postString('google_secret_clear') === '1') {
            $s->set('google_client_secret', '');
        } elseif ($googleSecret !== '') {
            $s->set('google_client_secret', $this->app->crypto()->encrypt($googleSecret));
        }
        if ($request->postString('turnstile_clear') === '1') {
            $s->set('turnstile_secret', '');
        } elseif ($turnstileSecret !== '') {
            $s->set('turnstile_secret', $this->app->crypto()->encrypt($turnstileSecret));
        }
        $this->app->pageCache()->clear();
        $this->audit($request, 'settings.update', null, null, ['site_name' => $v['site_name'], 'smtp' => $v['smtp_enabled']]);
        $this->flash('success', PanelText::t('Impostazioni salvate.'));
        $home = $this->app->pages()->findBySlug($v['home_slug']);
        if ($home === null || $home['status'] !== 'published') {
            $this->flash('warn', $home === null
                ? PanelText::t('Nessuna pagina ha lo slug "{slug}": finché non esiste, la radice del sito risponde "pagina non trovata".', ['slug' => $v['home_slug']])
                : PanelText::t('La pagina "{title}" non è pubblicata: finché non lo è, la radice del sito risponde "pagina non trovata".', ['title' => (string)$home['title']]));
        }
        return $this->redirect('/admin/settings');
    }

    /**
     * Sends a test email to the logged-in administrator.
     * @param array<string,string> $params
     */
    public function testEmail(Request $request, array $params): Response
    {
        $user = $this->app->auth()->user();
        if ($user === null) {
            return $this->redirect('/admin/login');
        }
        $limiter = $this->app->limiter();
        if ($limiter->retryAfter('mail-test', (string)$user['id'], 5, 600, 600) > 0) {
            $this->flash('error', PanelText::t('Troppi invii di prova: riprova tra qualche minuto.'));
            return $this->redirect('/admin/settings');
        }
        $limiter->hit('mail-test', (string)$user['id'], 600);
        $mailer = $this->app->mailer();
        $ok = $mailer->send(
            [(string)$user['email']],
            PanelText::t('Email di prova da {site}', ['site' => $this->app->settings()->get('site_name', \Aktora\Core\Brand::NAME)]),
            (new Email(PanelText::t('Prova'), PanelText::t('Email di prova')))
                ->status('ok', PanelText::t('L\'invio funziona'))
                ->para(PanelText::t('Questa è un\'email di prova inviata da {product}: se la leggi, le email del sito arrivano.', ['product' => \Aktora\Core\Brand::NAME]))
                ->facts([[PanelText::t('Metodo'), $mailer->usesSmtp() ? 'SMTP' : PanelText::t('mail() del server')], [PanelText::t('Inviata'), $this->app->time()->format(gmdate('Y-m-d H:i:s'))]])
                ->footer(PanelText::t('Le email si configurano in Impostazioni → Email.'))
        );
        $this->audit($request, 'settings.mail_test', null, null, ['ok' => $ok, 'smtp' => $mailer->usesSmtp()]);
        if ($ok) {
            $this->flash('success', $mailer->usesSmtp()
                ? PanelText::t('Email di prova inviata a {email} (via SMTP). Controlla anche lo spam.', ['email' => (string)$user['email']])
                : PanelText::t('Email di prova inviata a {email} (via mail() del server). Controlla anche lo spam.', ['email' => (string)$user['email']]));
        } else {
            $this->flash('error', PanelText::t('Invio non riuscito: {error}', ['error' => $mailer->lastError()]));
            $this->app->logger()->warning('Test email failed', ['error' => $mailer->lastError()]);
        }
        return $this->redirect('/admin/settings');
    }
}
