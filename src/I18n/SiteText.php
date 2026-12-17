<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\I18n;

use Aktora\Core\App;

/**
 * What visitors read that Aktora itself writes (tools, forms, consent banner, lists, search, protected pages), in the
 * language of the page being shown. Italian, English, German, French and Spanish come ready; "Multilingua" can
 * change any sentence and add other languages (their missing sentences fall back to English). The panel stays in
 * Italian: these are only the public texts.
 *
 * The language of the moment is set by whoever renders a page (PublicController, Composer) with setLang(); code
 * that builds pieces of a page (forms, lists, tools) asks t() without knowing which page it is in.
 */
final class SiteText
{
    /** code => name in its own language */
    public const BUILT_IN = ['it' => 'Italiano', 'en' => 'English', 'de' => 'Deutsch', 'fr' => 'Français', 'es' => 'Español'];

    /** key => [it, en, de, fr, es]; {name} placeholders are filled by t(). */
    public const TEXTS = [
        // Search
        'search.label' => ['Cerca nel sito', 'Search the site', 'Website durchsuchen', 'Rechercher sur le site', 'Buscar en el sitio'],
        'search.placeholder' => ['Cerca nel sito…', 'Search the site…', 'Website durchsuchen…', 'Rechercher sur le site…', 'Buscar en el sitio…'],
        'search.button' => ['Cerca', 'Search', 'Suchen', 'Rechercher', 'Buscar'],
        'search.results' => ['Risultati', 'Results', 'Ergebnisse', 'Résultats', 'Resultados'],
        'search.none_for' => ['Nessun risultato per «{q}»', 'No results for “{q}”', 'Keine Ergebnisse für „{q}“', 'Aucun résultat pour « {q} »', 'Ningún resultado para «{q}»'],
        'search.all' => ['Tutti i risultati ({n})', 'All results ({n})', 'Alle Ergebnisse ({n})', 'Tous les résultats ({n})', 'Todos los resultados ({n})'],
        'search.title' => ['Cerca nel sito', 'Search the site', 'Website durchsuchen', 'Rechercher sur le site', 'Buscar en el sitio'],
        'search.page_title' => ['Cerca: {q}', 'Search: {q}', 'Suche: {q}', 'Recherche : {q}', 'Buscar: {q}'],
        'search.count_0' => ['Nessun risultato per «{q}»', 'No results for “{q}”', 'Keine Ergebnisse für „{q}“', 'Aucun résultat pour « {q} »', 'Ningún resultado para «{q}»'],
        'search.count_1' => ['1 risultato per «{q}»', '1 result for “{q}”', '1 Ergebnis für „{q}“', '1 résultat pour « {q} »', '1 resultado para «{q}»'],
        'search.count_n' => ['{n} risultati per «{q}»', '{n} results for “{q}”', '{n} Ergebnisse für „{q}“', '{n} résultats pour « {q} »', '{n} resultados para «{q}»'],
        'search.prev' => ['← Precedenti', '← Previous', '← Zurück', '← Précédents', '← Anteriores'],
        'search.next' => ['Successivi →', 'Next →', 'Weiter →', 'Suivants →', 'Siguientes →'],
        'search.pages' => ['Pagine dei risultati', 'Result pages', 'Ergebnisseiten', 'Pages de résultats', 'Páginas de resultados'],
        'search.page_of' => ['Pagina {n} di {m}', 'Page {n} of {m}', 'Seite {n} von {m}', 'Page {n} sur {m}', 'Página {n} de {m}'],
        'search.too_many' => ['Troppe ricerche in poco tempo: riprova tra un minuto.', 'Too many searches in a short time: try again in a minute.', 'Zu viele Suchanfragen in kurzer Zeit: Bitte in einer Minute erneut versuchen.', 'Trop de recherches en peu de temps : réessayez dans une minute.', 'Demasiadas búsquedas en poco tiempo: inténtalo de nuevo en un minuto.'],
        // Protected pages
        'protected.title' => ['Pagina protetta', 'Protected page', 'Geschützte Seite', 'Page protégée', 'Página protegida'],
        'protected.text' => ['Per vedere questa pagina serve la password che ti è stata data.', 'You need the password you were given to see this page.', 'Für diese Seite brauchst du das Passwort, das du erhalten hast.', 'Pour voir cette page, il faut le mot de passe qui vous a été donné.', 'Para ver esta página necesitas la contraseña que te han dado.'],
        'protected.password' => ['Password', 'Password', 'Passwort', 'Mot de passe', 'Contraseña'],
        'protected.enter' => ['Entra', 'Enter', 'Öffnen', 'Entrer', 'Entrar'],
        'protected.wrong' => ['Password non corretta.', 'Wrong password.', 'Falsches Passwort.', 'Mot de passe incorrect.', 'Contraseña incorrecta.'],
        'protected.wait' => ['Troppi tentativi con una password sbagliata: riprova tra {n} minuti.', 'Too many wrong passwords: try again in {n} minutes.', 'Zu viele falsche Passwörter: Bitte in {n} Minuten erneut versuchen.', 'Trop de mots de passe erronés : réessayez dans {n} minutes.', 'Demasiadas contraseñas incorrectas: inténtalo de nuevo en {n} minutos.'],
        'protected.invalid' => ['Richiesta non valida: ricarica la pagina e riprova.', 'Invalid request: reload the page and try again.', 'Ungültige Anfrage: Seite neu laden und erneut versuchen.', 'Requête non valide : rechargez la page et réessayez.', 'Solicitud no válida: recarga la página e inténtalo de nuevo.'],
        // Maintenance (default page)
        'maintenance.title' => ['Torniamo presto', 'Back soon', 'Bald wieder da', 'De retour bientôt', 'Volvemos pronto'],
        'maintenance.message' => ['Stiamo lavorando al sito. Torna a trovarci tra poco.', 'We are working on the site. Please come back soon.', 'Wir arbeiten an der Website. Schau bald wieder vorbei.', 'Nous travaillons sur le site. Revenez bientôt.', 'Estamos trabajando en el sitio. Vuelve pronto.'],
        'not_found' => ['Pagina non trovata.', 'Page not found.', 'Seite nicht gefunden.', 'Page introuvable.', 'Página no encontrada.'],
        // Contact buttons and notice
        'contact.whatsapp' => ['Scrivici su WhatsApp', 'Message us on WhatsApp', 'Schreib uns auf WhatsApp', 'Écrivez-nous sur WhatsApp', 'Escríbenos por WhatsApp'],
        'contact.call' => ['Chiamaci', 'Call us', 'Ruf uns an', 'Appelez-nous', 'Llámanos'],
        'contact.email' => ['Scrivici un\'email', 'Send us an email', 'Schreib uns eine E-Mail', 'Envoyez-nous un e-mail', 'Envíanos un correo'],
        'contact.toggle' => ['Contattaci', 'Contact us', 'Kontakt', 'Contactez-nous', 'Contáctanos'],
        'notice.label' => ['Avviso', 'Notice', 'Hinweis', 'Avis', 'Aviso'],
        'notice.more' => ['Scopri di più', 'Learn more', 'Mehr erfahren', 'En savoir plus', 'Más información'],
        'notice.close' => ['Chiudi l\'avviso', 'Close the notice', 'Hinweis schließen', 'Fermer l\'avis', 'Cerrar el aviso'],
        // Content tools
        'toc.title' => ['Indice', 'Contents', 'Inhalt', 'Sommaire', 'Índice'],
        'lightbox.label' => ['Immagine ingrandita', 'Enlarged image', 'Vergrößertes Bild', 'Image agrandie', 'Imagen ampliada'],
        'lightbox.prev' => ['Immagine precedente', 'Previous image', 'Vorheriges Bild', 'Image précédente', 'Imagen anterior'],
        'lightbox.next' => ['Immagine successiva', 'Next image', 'Nächstes Bild', 'Image suivante', 'Imagen siguiente'],
        'close' => ['Chiudi', 'Close', 'Schließen', 'Fermer', 'Cerrar'],
        'slider.label' => ['Carosello', 'Carousel', 'Karussell', 'Carrousel', 'Carrusel'],
        'slider.prev' => ['Precedente', 'Previous', 'Zurück', 'Précédent', 'Anterior'],
        'slider.next' => ['Successiva', 'Next', 'Weiter', 'Suivant', 'Siguiente'],
        'slider.go' => ['Vai alla slide {n}', 'Go to slide {n}', 'Zu Folie {n}', 'Aller à la diapositive {n}', 'Ir a la diapositiva {n}'],
        'embed.video_text' => ['Caricando il video, {p} riceve il tuo indirizzo IP e può usare cookie.', 'If you load the video, {p} receives your IP address and may use cookies.', 'Beim Laden des Videos erhält {p} deine IP-Adresse und kann Cookies verwenden.', 'En chargeant la vidéo, {p} reçoit votre adresse IP et peut utiliser des cookies.', 'Al cargar el vídeo, {p} recibe tu dirección IP y puede usar cookies.'],
        'embed.map_text' => ['Caricando la mappa, {p} riceve il tuo indirizzo IP e può usare cookie.', 'If you load the map, {p} receives your IP address and may use cookies.', 'Beim Laden der Karte erhält {p} deine IP-Adresse und kann Cookies verwenden.', 'En chargeant la carte, {p} reçoit votre adresse IP et peut utiliser des cookies.', 'Al cargar el mapa, {p} recibe tu dirección IP y puede usar cookies.'],
        'embed.load_video' => ['Carica il video', 'Load the video', 'Video laden', 'Charger la vidéo', 'Cargar el vídeo'],
        'embed.load_map' => ['Mostra la mappa', 'Show the map', 'Karte anzeigen', 'Afficher la carte', 'Mostrar el mapa'],
        'embed.always' => ['Carica sempre i contenuti di {p}', 'Always load content from {p}', 'Inhalte von {p} immer laden', 'Toujours charger les contenus de {p}', 'Cargar siempre el contenido de {p}'],
        'embed.open' => ['Apri su {p} ↗', 'Open on {p} ↗', 'Auf {p} öffnen ↗', 'Ouvrir sur {p} ↗', 'Abrir en {p} ↗'],
        // Google reviews
        'reviews.google' => ['Recensioni Google', 'Google reviews', 'Google-Rezensionen', 'Avis Google', 'Reseñas de Google'],
        'reviews.count_1' => ['1 recensione', '1 review', '1 Rezension', '1 avis', '1 reseña'],
        'reviews.count_n' => ['{n} recensioni', '{n} reviews', '{n} Rezensionen', '{n} avis', '{n} reseñas'],
        'reviews.of5' => ['{r} su 5', '{r} out of 5', '{r} von 5', '{r} sur 5', '{r} de 5'],
        'reviews.label' => ['Recensioni', 'Reviews', 'Rezensionen', 'Avis', 'Reseñas'],
        'reviews.prev' => ['Recensione precedente', 'Previous review', 'Vorherige Rezension', 'Avis précédent', 'Reseña anterior'],
        'reviews.next' => ['Recensione successiva', 'Next review', 'Nächste Rezension', 'Avis suivant', 'Reseña siguiente'],
        // Language switcher
        'lang.label' => ['Lingua', 'Language', 'Sprache', 'Langue', 'Idioma'],
        // Lists (<!--elenco:…-->)
        'list.empty' => ['Nessun contenuto pubblicato.', 'Nothing published yet.', 'Noch nichts veröffentlicht.', 'Aucun contenu publié.', 'Todavía no hay contenido publicado.'],
        'list.months' => ['gennaio,febbraio,marzo,aprile,maggio,giugno,luglio,agosto,settembre,ottobre,novembre,dicembre',
            'January,February,March,April,May,June,July,August,September,October,November,December',
            'Januar,Februar,März,April,Mai,Juni,Juli,August,September,Oktober,November,Dezember',
            'janvier,février,mars,avril,mai,juin,juillet,août,septembre,octobre,novembre,décembre',
            'enero,febrero,marzo,abril,mayo,junio,julio,agosto,septiembre,octubre,noviembre,diciembre'],
        'list.date' => ['{d} {m} {y}', '{m} {d}, {y}', '{d}. {m} {y}', '{d} {m} {y}', '{d} de {m} de {y}'],
        // Forms
        'form.submit' => ['Invia', 'Send', 'Senden', 'Envoyer', 'Enviar'],
        'form.required' => ['Campo obbligatorio.', 'This field is required.', 'Pflichtfeld.', 'Champ obligatoire.', 'Campo obligatorio.'],
        'form.invalid' => ['Valore non valido.', 'Invalid value.', 'Ungültiger Wert.', 'Valeur non valide.', 'Valor no válido.'],
        'form.email' => ['Indirizzo email non valido.', 'Invalid email address.', 'Ungültige E-Mail-Adresse.', 'Adresse e-mail non valide.', 'Dirección de correo no válida.'],
        'form.phone' => ['Numero di telefono non valido.', 'Invalid phone number.', 'Ungültige Telefonnummer.', 'Numéro de téléphone non valide.', 'Número de teléfono no válido.'],
        'form.choice' => ['Scelta non valida.', 'Invalid choice.', 'Ungültige Auswahl.', 'Choix non valide.', 'Opción no válida.'],
        'form.too_long' => ['Testo troppo lungo (max {n} caratteri).', 'Text too long (max {n} characters).', 'Text zu lang (max. {n} Zeichen).', 'Texte trop long ({n} caractères max).', 'Texto demasiado largo (máx. {n} caracteres).'],
        'form.number' => ['Inserisci un numero.', 'Enter a number.', 'Gib eine Zahl ein.', 'Saisissez un nombre.', 'Introduce un número.'],
        'form.date' => ['Data non valida.', 'Invalid date.', 'Ungültiges Datum.', 'Date non valide.', 'Fecha no válida.'],
        'form.unavailable' => ['Modulo non disponibile.', 'This form is not available.', 'Formular nicht verfügbar.', 'Formulaire indisponible.', 'Formulario no disponible.'],
        'form.bad_request' => ['Richiesta non valida.', 'Invalid request.', 'Ungültige Anfrage.', 'Requête non valide.', 'Solicitud no válida.'],
        'form.too_many' => ['Troppi invii. Riprova tra qualche minuto.', 'Too many submissions. Try again in a few minutes.', 'Zu viele Sendungen. Bitte in ein paar Minuten erneut versuchen.', 'Trop d\'envois. Réessayez dans quelques minutes.', 'Demasiados envíos. Inténtalo de nuevo en unos minutos.'],
        'form.spam' => ['Verifica anti-spam non superata. Riprova.', 'Spam check failed. Please try again.', 'Spam-Prüfung nicht bestanden. Bitte erneut versuchen.', 'Vérification anti-spam échouée. Réessayez.', 'No se ha superado la verificación anti-spam. Inténtalo de nuevo.'],
        'form.spam_off' => ['Verifica anti-spam non configurata.', 'Spam check not configured.', 'Spam-Prüfung nicht eingerichtet.', 'Vérification anti-spam non configurée.', 'Verificación anti-spam no configurada.'],
        'form.broken' => ['Modulo configurato male.', 'This form is not set up correctly.', 'Formular falsch eingerichtet.', 'Formulaire mal configuré.', 'Formulario mal configurado.'],
        'form.sent' => ['Messaggio inviato, grazie.', 'Message sent, thank you.', 'Nachricht gesendet, danke.', 'Message envoyé, merci.', 'Mensaje enviado, gracias.'],
        'form.thanks' => ['Grazie', 'Thank you', 'Danke', 'Merci', 'Gracias'],
        'form.oops' => ['Ops', 'Oops', 'Hoppla', 'Oups', 'Vaya'],
        'form.back' => ['Torna al sito', 'Back to the site', 'Zurück zur Website', 'Retour au site', 'Volver al sitio'],
        // Consent banner (Monitoraggio e pixel)
        'consent.text' => ['Usiamo strumenti di statistica e di marketing solo con il tuo consenso. Puoi accettarli, rifiutarli o scegliere per categoria, e cambiare idea quando vuoi da "Preferenze cookie".',
            'We use statistics and marketing tools only with your consent. You can accept them, refuse them or choose by category, and change your mind at any time from "Cookie preferences".',
            'Wir verwenden Statistik- und Marketing-Tools nur mit deiner Einwilligung. Du kannst sie annehmen, ablehnen oder nach Kategorien auswählen und deine Wahl jederzeit unter „Cookie-Einstellungen“ ändern.',
            'Nous utilisons des outils de statistiques et de marketing uniquement avec votre consentement. Vous pouvez les accepter, les refuser ou choisir par catégorie, et changer d\'avis à tout moment depuis « Préférences cookies ».',
            'Usamos herramientas de estadística y marketing solo con tu consentimiento. Puedes aceptarlas, rechazarlas o elegir por categoría, y cambiar de opinión cuando quieras en «Preferencias de cookies».'],
        'consent.label' => ['Preferenze cookie', 'Cookie preferences', 'Cookie-Einstellungen', 'Préférences cookies', 'Preferencias de cookies'],
        'consent.policy' => ['Informativa', 'Privacy policy', 'Datenschutz', 'Politique de confidentialité', 'Política de privacidad'],
        'consent.accept' => ['Accetta tutti', 'Accept all', 'Alle akzeptieren', 'Tout accepter', 'Aceptar todo'],
        'consent.reject' => ['Rifiuta', 'Refuse', 'Ablehnen', 'Refuser', 'Rechazar'],
        'consent.custom' => ['Personalizza', 'Customize', 'Anpassen', 'Personnaliser', 'Personalizar'],
        'consent.save' => ['Salva le scelte', 'Save choices', 'Auswahl speichern', 'Enregistrer les choix', 'Guardar la elección'],
        'consent.stats' => ['Statistiche', 'Statistics', 'Statistik', 'Statistiques', 'Estadísticas'],
        'consent.stats_help' => ['Ci aiutano a capire come viene usato il sito.', 'They help us understand how the site is used.', 'Sie helfen uns zu verstehen, wie die Website genutzt wird.', 'Ils nous aident à comprendre comment le site est utilisé.', 'Nos ayudan a entender cómo se usa el sitio.'],
        'consent.marketing' => ['Marketing', 'Marketing', 'Marketing', 'Marketing', 'Marketing'],
        'consent.marketing_help' => ['Servono a misurare e mostrare pubblicità.', 'They measure and show advertising.', 'Sie messen und zeigen Werbung.', 'Ils servent à mesurer et afficher de la publicité.', 'Sirven para medir y mostrar publicidad.'],
    ];

    private const COLUMN = ['it' => 0, 'en' => 1, 'de' => 2, 'fr' => 3, 'es' => 4];

    private string $lang = 'it';

    public function __construct(private App $app)
    {
    }

    /** The language of the page being rendered: its base code ("en-GB" → "en"), lower case. */
    public function setLang(string $lang): void
    {
        $this->lang = self::base($lang);
    }

    public function lang(): string
    {
        return $this->lang;
    }

    /**
     * Only two or three lower-case letters come out ("it" for anything else).
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     */
    public static function base(string $lang): string
    {
        $base = strtolower(explode('-', trim($lang))[0]);
        return preg_match('/^[a-z]{2,3}$/D', $base) === 1 ? $base : 'it';
    }

    /**
     * A sentence in the current language (or $lang): the site's own version if "Multilingua" changed it, then the
     * built-in one, then English (languages Aktora does not ship), then Italian.
     * @param array<string,string|int> $vars
     */
    public function t(string $key, array $vars = [], ?string $lang = null): string
    {
        $lang = $lang !== null ? self::base($lang) : $this->lang;
        $text = $this->override($lang, $key);
        if ($text === null) {
            $row = self::TEXTS[$key] ?? null;
            if ($row === null) {
                return $key;
            }
            $text = $row[self::COLUMN[$lang] ?? 1];
        }
        if ($vars === []) {
            return $text;
        }
        $repl = [];
        foreach ($vars as $k => $v) {
            $repl['{' . $k . '}'] = (string)$v;
        }
        return strtr($text, $repl);
    }

    /** The ready-made sentence (English for languages Aktora does not ship), whatever the site changed. */
    public static function builtIn(string $key, string $lang): string
    {
        $row = self::TEXTS[$key] ?? null;
        return $row === null ? $key : $row[self::COLUMN[self::base($lang)] ?? 1];
    }

    /** @var array<string, array<string,string>>|null */
    private ?array $overrides = null;

    private function override(string $lang, string $key): ?string
    {
        if ($this->overrides === null) {
            $this->overrides = [];
            if ($this->app->tools()->enabled('languages')) {
                $this->overrides = $this->app->languages()->texts();
            }
        }
        $v = $this->overrides[$lang][$key] ?? null;
        return is_string($v) && $v !== '' ? $v : null;
    }

    /** Forget cached site versions (after the tool was saved). */
    public function reset(): void
    {
        $this->overrides = null;
    }
}
