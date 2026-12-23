<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\App;
use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\Forms\FormFields;
use Aktora\I18n\PanelText;
use Aktora\Notify\Email;
use Aktora\Security\Privacy;

final class FormSubmitController extends BaseController
{
    /** @param array<string,string> $params */
    public function submit(Request $request, array $params): Response
    {
        $t = $this->app->text();
        $t->setLang($this->visitorLang($request));
        $form = $this->app->forms()->findBySlug($params['slug']);
        if ($form === null || (int)$form['active'] !== 1) {
            return $this->fail($request, null, 404, ['_form' => $t->t('form.unavailable')]);
        }
        if (!$this->sameSite($request)) {
            return $this->fail($request, $form, 403, ['_form' => $t->t('form.bad_request')]);
        }
        $limiter = $this->app->limiter();
        if ($limiter->retryAfter('form', $request->ip, 10, 600, 600) > 0) {
            return $this->fail($request, $form, 429, ['_form' => $t->t('form.too_many')]);
        }
        $limiter->hit('form', $request->ip, 600);

        // Honeypot: bots fill every field; humans never see this one. Pretend success so the bot learns nothing.
        $hp = (string)$form['honeypot'];
        if ($hp !== '' && (string)($request->post[$hp] ?? '') !== '') {
            $this->auditVisitor($request, 'form.honeypot', (string)$form['id']);
            return $this->success($request, $form);
        }

        if ((int)$form['turnstile'] === 1) {
            $secret = $this->app->turnstileSecret();
            $token = $request->postString('cf-turnstile-response');
            if ($secret === '' || !$this->app->turnstile()->verify($secret, $token, '', $this->turnstileHosts())) {
                $reason = $secret === '' ? 'no-secret' : $this->app->turnstile()->lastError();
                $this->app->logger()->warning('Turnstile refused', ['where' => 'form ' . (string)$form['slug'], 'reason' => $reason]);
                $this->auditVisitor($request, 'form.turnstile_failed', (string)$form['id'], ['configured' => $secret !== '', 'reason' => $reason]);
                return $this->fail($request, $form, 422, ['_form' => $t->t($secret === '' ? 'form.spam_off' : 'form.spam')]);
            }
        }

        [$fields, $parseErrors] = FormFields::parse((string)$form['fields']);
        if ($parseErrors) {
            return $this->fail($request, $form, 500, ['_form' => $t->t('form.broken')]);
        }
        [$values, $errors] = FormFields::validate($fields, $request->post, static fn(string $key, array $vars): string => $t->t($key, $vars));
        if ($errors) {
            return $this->fail($request, $form, 422, $errors);
        }

        $id = 0;
        if ((int)$form['store'] === 1) {
            [$ip, $userAgent] = $this->visitor($request);
            $id = $this->app->forms()->addSubmission((int)$form['id'], $values, $ip, $userAgent);
        }
        $this->notify($form, $fields, $values, $request);
        $this->auditVisitor($request, 'form.submitted', (string)$form['id'], ['submission' => $id]);
        return $this->success($request, $form);
    }

    /**
     * @param array<string,mixed> $form
     * @param list<array<string,mixed>> $fields
     * @param array<string,string> $values
     */
    private function notify(array $form, array $fields, array $values, Request $request): void
    {
        $recipients = array_filter(array_map('trim', explode(',', (string)($form['recipients'] ?? ''))));
        if ($recipients === []) {
            return;
        }
        $replyTo = null;
        $rows = [];
        foreach ($fields as $f) {
            $name = (string)$f['name'];
            $rows[] = [(string)$f['label'], $values[$name] ?? ''];
            if (!empty($f['reply_to']) && self::plainAddress($values[$name] ?? '')) {
                $replyTo = $values[$name];
            }
        }
        $ip = $this->visitor($request)[0];
        // For the site's managers (addresses, not users): in the site's language, whoever sent the form.
        [$subject, $body] = PanelText::inLanguage(App::panelLanguageOf(null, $this->app->settings()), function () use ($form, $rows, $ip, $replyTo): array {
            $subject = (string)($form['subject'] ?: PanelText::t('Nuovo messaggio da {form}', ['form' => (string)$form['name']]));
            $body = (new Email(PanelText::t('Modulo di contatto'), PanelText::t('Nuovo messaggio dal modulo "{form}"', ['form' => (string)$form['name']])))
                ->status('info', PanelText::t('Nuovo messaggio'))
                ->rows($rows)
                ->facts([[PanelText::t('Ricevuto'), $this->app->time()->format(gmdate('Y-m-d H:i:s'))], ['IP', $ip]]);
            if ($replyTo !== null) {
                $body->button(PanelText::t('Rispondi'), 'mailto:' . $replyTo)->note(PanelText::t('Rispondendo a questa email scrivi direttamente a {email}.', ['email' => $replyTo]), false);
            }
            $body->footer((int)$form['store'] === 1 ? PanelText::t('Il messaggio è salvato anche nel pannello, in Contenuti → Moduli.') : '');
            return [$subject, $body];
        });
        if (!$this->app->mailer()->send(array_values($recipients), $subject, $body, $replyTo)) {
            $this->app->logger()->warning('Form notification email failed', ['form' => $form['slug']]);
        }
    }

    /**
     * An address a visitor may use as Reply-To: only the plain form (letters, digits, . _ + - before the @, a real
     * domain after it). Quoted local parts, "?", "%" and "&" are valid addresses too, but they would let the visitor
     * put a link or the headers of the reply (bcc, subject) in the owner's email.
     */
    private static function plainAddress(string $v): bool
    {
        return strlen($v) <= 254 && preg_match('/^[A-Za-z0-9._+-]{1,64}@(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,63}$/D', $v) === 1
            && filter_var($v, FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * The visitor's IP and browser as Aktora may keep them anywhere (message, email, activity log): with "anonymize"
     * on (the default) the IP loses its last part and the browser is not kept, so no copy can point to a person.
     * @return array{0: string, 1: string}
     */
    private function visitor(Request $request): array
    {
        return $this->app->settings()->get('anonymize_ip', '1') === '1'
            ? [Privacy::anonymizeIp($request->ip), '']
            : [$request->ip, $request->userAgent()];
    }

    /** @param array<string,mixed> $details */
    private function auditVisitor(Request $request, string $action, string $formId, array $details = []): void
    {
        [$ip, $userAgent] = $this->visitor($request);
        $this->app->audit()->record($this->currentUserId(), $action, 'form', $formId, $ip, $userAgent, $details);
    }

    /** @param array<string,mixed> $form */
    private function success(Request $request, array $form): Response
    {
        // The form's own message is written in the main language; visitors of the other languages get the built-in one.
        $text = $this->app->text();
        $own = (string)($form['success_message'] ?? '');
        $message = $own !== '' && $text->lang() === $this->app->languages()->main() ? $own : $text->t('form.sent');
        if ($request->wantsJson()) {
            return Response::json(['ok' => true, 'message' => $message]);
        }
        $url = (string)($form['success_url'] ?? '');
        if ($url !== '') {
            return Response::redirect(str_starts_with($url, '/') ? $this->app->url($url) : $url);
        }
        $referer = $request->header('referer');
        $back = $this->sameSite($request) && is_string($referer) && preg_match('#^https?://#i', $referer) === 1 ? $referer : $this->app->url('/');
        return Response::html($this->page($message, $back, true))->withHeader('Cache-Control', 'no-store')->withHeader('X-Robots-Tag', 'noindex');
    }

    /**
     * @param array<string,mixed>|null $form
     * @param array<string,string> $errors
     */
    private function fail(Request $request, ?array $form, int $status, array $errors): Response
    {
        if ($request->wantsJson()) {
            return Response::json(['ok' => false, 'errors' => $errors], $status);
        }
        $referer = $request->header('referer');
        $back = $this->sameSite($request) && is_string($referer) && preg_match('#^https?://#i', $referer) === 1 ? $referer : $this->app->url('/');
        // Each error under the label the visitor saw, not the field's internal name (WCAG 3.3.1).
        $labels = [];
        foreach ((array)json_decode((string)($form['fields'] ?? '[]'), true) as $f) {
            if (is_array($f) && is_string($f['name'] ?? null) && is_string($f['label'] ?? null) && trim($f['label']) !== '') {
                $labels[$f['name']] = trim($f['label']);
            }
        }
        $text = implode(' ', array_map(fn($k, $v) => ($k === '_form' ? '' : ($labels[$k] ?? $k) . ': ') . $v, array_keys($errors), $errors));
        return Response::html($this->page($text, $back, false), $status)->withHeader('Cache-Control', 'no-store')->withHeader('X-Robots-Tag', 'noindex');
    }

    /**
     * The language of the page the form was sent from (its address in the Referer), the main one otherwise: the
     * answer speaks the visitor's language.
     */
    private function visitorLang(Request $request): string
    {
        $languages = $this->app->languages();
        $referer = $request->header('referer');
        $path = is_string($referer) ? (string)parse_url($referer, PHP_URL_PATH) : '';
        $base = rtrim($this->app->url('/'), '/');
        if ($base !== '' && str_starts_with($path, $base)) {
            $path = substr($path, strlen($base));
        }
        $slug = trim($path, '/');
        $page = $slug === '' ? $this->app->pages()->findPublishedBySlug($this->app->settings()->get('home_slug', 'home'))
            : (\Aktora\Pages\PageRepository::isValidSlug($slug) ? $this->app->pages()->findPublishedBySlug($slug) : null);
        return $page !== null ? $languages->forPage((string)$page['lang']) : $languages->main();
    }

    /**
     * Requests must come from the site itself (Origin/Referer) to keep third-party pages from posting into our forms:
     * the same scheme, host and port as the site's address, or as the address this request came to (with the
     * site's scheme). Another port or plain http on the same host is another origin.
     */
    private function sameSite(Request $request): bool
    {
        $source = $request->header('origin') ?? $request->header('referer');
        if ($source === null || $source === 'null') {
            return false;
        }
        $from = self::origin($source);
        if ($from === null) {
            return false;
        }
        $site = self::origin($this->app->settings()->get('site_url', ''));
        $scheme = $site !== null ? $site[0] : ($request->secure ? 'https' : 'http');
        $allowed = [self::origin($scheme . '://' . ($request->header('host') ?? $request->host)), $site];
        return in_array($from, $allowed, true);
    }

    /** @return array{0:string, 1:string, 2:int}|null scheme, host, port (the default one when not written) */
    private static function origin(string $url): ?array
    {
        $p = parse_url($url);
        if (!is_array($p) || !isset($p['scheme'], $p['host'])) {
            return null;
        }
        $scheme = strtolower($p['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }
        return [$scheme, rtrim(strtolower($p['host']), '.'), $p['port'] ?? ($scheme === 'https' ? 443 : 80)];
    }

    /**
     * The host names a Turnstile check of a public form may have been solved on: the site's own (and its www twin)
     * and the panel's, when it has an address of its own.
     * @return list<string>
     */
    private function turnstileHosts(): array
    {
        $hosts = [];
        $site = self::origin($this->app->settings()->get('site_url', ''));
        if ($site !== null) {
            $hosts[] = $site[1];
            $hosts[] = str_starts_with($site[1], 'www.') ? substr($site[1], 4) : 'www.' . $site[1];
        }
        $panel = $this->app->panelAddress();
        if ($panel->active() && $panel->host() !== '') {
            $hosts[] = $panel->host();
        }
        return $hosts;
    }

    /**
     * The answer to a form sent without JavaScript: a page of the site (its style, automatic fragments and
     * tracking, like /cerca) with the outcome in a card that takes the site's colours and fonts when it has them.
     */
    private function page(string $message, string $back, bool $ok): string
    {
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $t = $this->app->text();
        $title = $t->t($ok ? 'form.thanks' : 'form.oops');
        $icon = $ok
            ? '<path d="M5 12.5l4.2 4.2L19 7"/>'
            : '<path d="M12 7v6"/><path d="M12 16.5v.5"/>';
        $html = '<main class="aktora-form-result' . ($ok ? '' : ' is-error') . '"><div class="afr-card">'
            . '<svg class="afr-icon" viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">' . $icon . '</svg>'
            . '<h1>' . $e($title) . '</h1><p class="afr-message">' . $e($message) . '</p>'
            . '<p><a class="afr-back" href="' . $e($back) . '">' . $e($t->t('form.back')) . '</a></p></div></main>';
        $css = '.aktora-form-result{min-height:70vh;display:grid;place-items:center;padding:3rem 1rem;box-sizing:border-box;font-family:var(--font-testo,system-ui,-apple-system,"Segoe UI",Roboto,sans-serif);line-height:1.55}'
            . '.aktora-form-result .afr-card{width:100%;max-width:34rem;box-sizing:border-box;padding:2.5rem 2rem;text-align:center;border-radius:1.25rem;color:var(--colore-testo,#1a1440);'
            . 'background:color-mix(in srgb,var(--colore-sfondo,#fff) 88%,var(--colore-primario,#5b31e3) 12%);border:1px solid color-mix(in srgb,var(--colore-primario,#5b31e3) 25%,transparent);box-shadow:0 24px 60px -30px color-mix(in srgb,var(--colore-primario,#5b31e3) 55%,transparent)}'
            . '.aktora-form-result .afr-icon{width:3.5rem;height:3.5rem;padding:.75rem;box-sizing:border-box;border-radius:50%;color:#fff;background:var(--colore-primario,#5b31e3)}'
            . '.aktora-form-result.is-error .afr-icon{background:#c0362c}'
            . '.aktora-form-result h1{margin:1rem 0 .5rem;font-family:var(--font-h1,inherit);font-size:clamp(1.8rem,5vw,2.4rem);line-height:1.15}'
            . '.aktora-form-result .afr-message{margin:0 0 1.75rem;opacity:.85;overflow-wrap:anywhere}'
            . '.aktora-form-result .afr-back{display:inline-flex;align-items:center;min-height:2.9rem;padding:0 1.5rem;border-radius:999px;background:var(--colore-primario,#5b31e3);color:#fff;font-weight:600;text-decoration:none}'
            . '.aktora-form-result .afr-back:hover,.aktora-form-result .afr-back:focus-visible{filter:brightness(1.1)}';
        $virtual = [
            'id' => 0, 'slug' => '', 'lang' => $t->lang(), 'html' => $html, 'css' => $css, 'js' => '', 'head' => '',
            'title' => $title, 'meta_title' => '', 'meta_description' => '', 'no_index' => 1,
        ];
        $composer = $this->app->composer();
        $virtual = $composer->withTracking($composer->withAutomatic($virtual));
        $virtual['tools_body_end'] = $this->app->tools()->forPage(0, true);
        $out = $this->app->renderer()->render($virtual, $this->app->settings()->get('site_name', ''), [], $composer->fragmentsFor((string)$virtual['html']));
        return $this->app->tools()->enhance($out, $virtual);
    }
}
