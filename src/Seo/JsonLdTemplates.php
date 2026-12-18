<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Seo;

/**
 * Ready-made JSON-LD for the page editor's buttons: filled with what is known (title, address), the rest is
 * left for the author (or an assistant) to complete.
 */
final class JsonLdTemplates
{
    /** @return array<string, array{label:string, json:string}> */
    public static function all(string $title, string $pageUrl, string $homeUrl): array
    {
        $org = ['@id' => $homeUrl . '#organization'];
        $title = $title !== '' ? $title : 'Titolo';
        $templates = [
            'faq' => [\Aktora\I18n\PanelText::t('Domande frequenti'), [
                '@context' => 'https://schema.org',
                '@type' => 'FAQPage',
                'mainEntity' => [
                    ['@type' => 'Question', 'name' => 'Prima domanda?', 'acceptedAnswer' => ['@type' => 'Answer', 'text' => 'Risposta alla prima domanda.']],
                    ['@type' => 'Question', 'name' => 'Seconda domanda?', 'acceptedAnswer' => ['@type' => 'Answer', 'text' => 'Risposta alla seconda domanda.']],
                ],
            ]],
            'service' => [\Aktora\I18n\PanelText::t('Servizio'), [
                '@context' => 'https://schema.org',
                '@type' => 'Service',
                'name' => $title,
                'description' => 'Descrizione del servizio.',
                'serviceType' => 'Tipo di servizio',
                'provider' => $org,
                'areaServed' => 'Città o zona',
                'url' => $pageUrl,
            ]],
            'event' => [\Aktora\I18n\PanelText::t('Evento'), [
                '@context' => 'https://schema.org',
                '@type' => 'Event',
                'name' => $title,
                'description' => 'Descrizione dell\'evento.',
                'startDate' => '2026-12-01T20:00:00+01:00',
                'endDate' => '2026-12-01T23:00:00+01:00',
                'eventStatus' => 'https://schema.org/EventScheduled',
                'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
                'location' => [
                    '@type' => 'Place',
                    'name' => 'Nome del luogo',
                    'address' => ['@type' => 'PostalAddress', 'streetAddress' => 'Via…', 'addressLocality' => 'Città', 'postalCode' => '00000', 'addressCountry' => 'IT'],
                ],
                'organizer' => $org,
                'url' => $pageUrl,
            ]],
            'article' => [\Aktora\I18n\PanelText::t('Articolo'), [
                '@context' => 'https://schema.org',
                '@type' => 'Article',
                'headline' => $title,
                'description' => 'Riassunto dell\'articolo.',
                'author' => ['@type' => 'Person', 'name' => 'Nome dell\'autore'],
                'publisher' => $org,
                'mainEntityOfPage' => $pageUrl,
                'datePublished' => '2026-12-01',
            ]],
        ];
        $out = [];
        foreach ($templates as $key => [$label, $data]) {
            $out[$key] = ['label' => $label, 'json' => (string)json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
        }
        return $out;
    }
}
