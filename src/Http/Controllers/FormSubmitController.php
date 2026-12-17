<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\Forms\FormFields;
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
            if ($secret === '' || !$this->app->turnstile()->verify($secret, $token)) {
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
        $subject = (string)($form['subject'] ?: 'Nuovo messaggio da ' . $form['name']);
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
        $body = (new Email('Modulo di contatto', 'Nuovo messaggio dal modulo "' . $form['name'] . '"'))
            ->status('info', 'Nuovo messaggio')
            ->rows($rows)
            ->facts([['Ricevuto', $this->app->time()->format(gmdate('Y-m-d H:i:s'))], ['IP', $ip]]);
        if ($replyTo !== null) {
            $body->button('Rispondi', 'mailto:' . $replyTo)->note('Rispondendo a questa email scrivi direttamente a ' . $replyTo . '.', false);
        }
        $body->footer((int)$form['store'] === 1 ? 'Il messaggio è salvato anche nel pannello, in Contenuti → Moduli.' : '');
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
        return Response::html($this->page($message, $back, true));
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
        $text = implode(' ', array_map(fn($k, $v) => ($k === '_form' ? '' : "$k: ") . $v, array_keys($errors), $errors));
        return Response::html($this->page($text, $back, false), $status);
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

    /** Requests must come from the site itself (Origin/Referer) to keep third-party pages from posting into our forms. */
    private function sameSite(Request $request): bool
    {
        $source = $request->header('origin') ?? $request->header('referer');
        if ($source === null || $source === 'null') {
            return false;
        }
        $host = parse_url($source, PHP_URL_HOST);
        $expected = strtolower(explode(':', $request->header('host') ?? $request->host)[0]);
        return is_string($host) && strtolower($host) === $expected;
    }

    private function page(string $message, string $back, bool $ok): string
    {
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $siteName = $this->app->settings()->get('site_name', '');
        $t = $this->app->text();
        return '<!DOCTYPE html><html lang="' . $e($t->lang()) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>' . $e($siteName) . '</title>'
            . '<style>body{font-family:system-ui,sans-serif;display:grid;place-items:center;min-height:100vh;margin:0;color:#222;background:#fafafa}.box{max-width:520px;padding:2rem;text-align:center}a{color:#2563eb}</style></head>'
            . '<body><div class="box"><h1>' . $e($t->t($ok ? 'form.thanks' : 'form.oops')) . '</h1><p>' . $e($message) . '</p><p><a href="' . $e($back) . '">' . $e($t->t('form.back')) . '</a></p></div></body></html>';
    }
}
