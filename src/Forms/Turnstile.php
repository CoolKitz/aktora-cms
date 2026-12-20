<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Forms;

final class Turnstile
{
    private const ENDPOINT = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    /** @var callable(string $url, array<string,string> $post): (string|false) */
    private $transport;

    /** @param null|callable(string, array<string,string>): (string|false) $transport */
    public function __construct(?callable $transport = null)
    {
        $this->transport = $transport ?? [self::class, 'httpPost'];
    }

    /** Why the last verification failed: Cloudflare's error codes, or no-secret, no-response, unreachable, bad-answer. */
    private string $lastError = '';

    /**
     * $ip is optional for Cloudflare: the form of a visitor does not send it (the anonymised IP goes nowhere).
     * $hostnames: when given, the page the check was solved on (Cloudflare's "hostname") must be one of them.
     * @param list<string> $hostnames
     */
    public function verify(string $secret, string $token, string $ip = '', array $hostnames = []): bool
    {
        $this->lastError = '';
        if ($secret === '') {
            $this->lastError = 'no-secret';
            return false;
        }
        if ($token === '' || strlen($token) > 2048) {
            $this->lastError = 'no-response';
            return false;
        }
        $body = ($this->transport)(self::ENDPOINT, ['secret' => $secret, 'response' => $token] + ($ip !== '' ? ['remoteip' => $ip] : []));
        if (!is_string($body)) {
            $this->lastError = 'unreachable';
            return false;
        }
        $json = json_decode($body, true);
        if (is_array($json) && ($json['success'] ?? false) === true) {
            $host = $json['hostname'] ?? null;
            if ($hostnames !== [] && is_string($host) && !in_array(rtrim(strtolower($host), '.'), array_map('strtolower', $hostnames), true)) {
                // A token solved on another site that shows our site key (Cloudflare lets a key be used on several
                // domains): not a visitor of this site.
                $this->lastError = 'hostname-mismatch';
                return false;
            }
            return true;
        }
        $codes = is_array($json) && is_array($json['error-codes'] ?? null) ? array_filter($json['error-codes'], 'is_string') : [];
        // Cloudflare's codes are short words; anything else is not kept (the log must not take what an answer says).
        $codes = array_values(array_filter($codes, static fn(string $c): bool => preg_match('/^[a-z0-9-]{1,40}$/', $c) === 1));
        $this->lastError = $codes !== [] ? implode(',', array_slice($codes, 0, 5)) : 'bad-answer';
        return false;
    }

    public function lastError(): string
    {
        return $this->lastError;
    }

    /**
     * What the panel says when the check failed, from why it failed: the person in front of it can act on it (wait,
     * reload) or knows to tell an administrator (a setting is wrong). The code stays visible for whoever looks into it.
     */
    public function refusalMessage(): string
    {
        $codes = explode(',', $this->lastError);
        $code = ['code' => $this->lastError !== '' ? $this->lastError : \Aktora\I18n\PanelText::t('sconosciuto')];
        return match (true) {
            in_array('no-response', $codes, true), in_array('missing-input-response', $codes, true)
                => \Aktora\I18n\PanelText::t('Verifica anti-bot non superata: il riquadro della verifica non ha dato una risposta: attendi che finisca (o che compaia la casella da spuntare), poi invia di nuovo. Se non compare nulla, il widget di Cloudflare potrebbe non ammettere questo dominio. (codice: {code})', $code),
            in_array('timeout-or-duplicate', $codes, true) => \Aktora\I18n\PanelText::t('Verifica anti-bot non superata: la verifica è scaduta o era già stata usata: ricarica la pagina e riprova. (codice: {code})', $code),
            in_array('invalid-input-secret', $codes, true), in_array('missing-input-secret', $codes, true), in_array('no-secret', $codes, true)
                => \Aktora\I18n\PanelText::t('Verifica anti-bot non superata: la chiave segreta di Turnstile salvata nel sito non è valida: un amministratore deve controllarla (Impostazioni → Turnstile). (codice: {code})', $code),
            in_array('invalid-input-response', $codes, true) => \Aktora\I18n\PanelText::t('Verifica anti-bot non superata: Cloudflare non riconosce la risposta della verifica: ricarica la pagina e riprova; se succede ancora, la chiave del sito e la chiave segreta potrebbero non essere della stessa coppia. (codice: {code})', $code),
            in_array('unreachable', $codes, true) => \Aktora\I18n\PanelText::t('Verifica anti-bot non superata: il server non è riuscito a contattare Cloudflare: riprova tra poco; se continua, l\'hosting potrebbe bloccare le connessioni verso challenges.cloudflare.com. (codice: {code})', $code),
            default => \Aktora\I18n\PanelText::t('Verifica anti-bot non superata: Cloudflare ha rifiutato la verifica. (codice: {code})', $code),
        };
    }

    /** @param array<string,string> $post */
    public static function httpPost(string $url, array $post): string|false
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch === false) {
                return false;
            }
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => http_build_query($post),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 8,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_SSL_VERIFYPEER => true,
            ]);
            $out = curl_exec($ch);
            curl_close($ch);
            return is_string($out) ? $out : false;
        }
        $ctx = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content' => http_build_query($post),
            'timeout' => 8,
        ]]);
        $out = @file_get_contents($url, false, $ctx);
        return is_string($out) ? $out : false;
    }
}
