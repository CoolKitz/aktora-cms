# Software di terze parti in Aktora

Componenti di altri autori che arrivano nei siti con il pacchetto di Aktora, con versione, licenza (identificatore SPDX), copyright e dove si trova il testo della licenza. Versioni e copyright sono ricavati da `composer.lock`, `resources/editor/package-lock.json` e dai file di licenza dei pacchetti.

Nel pacchetto questo file si trova in `public/assets/THIRD-PARTY-NOTICES.md`. I file di licenza originali di `vendor/` restano accanto al codice di ogni libreria.

Gli strumenti usati solo per sviluppare e provare non arrivano ai siti e non sono elencati qui: PHPUnit, PHPStan, Psalm, esbuild, `chillerlan/php-qrcode` (lettore di QR per i test) e le loro dipendenze.

## PHP (cartella `vendor/`)

| Componente | Versione | Licenza | Copyright | Testo della licenza |
|---|---|---|---|---|
| PHPMailer (`phpmailer/phpmailer`) | 7.2.0 | `LGPL-2.1-only` | Copyright 2012–2020 Marcus Bointon; 2010–2012 Jim Jagielski; 2004–2009 Andy Prevost; 2009–2010 Michael Rushton (convalida degli indirizzi); fondatore originale Brent R. Matzelle | `vendor/phpmailer/phpmailer/LICENSE`; https://spdx.org/licenses/LGPL-2.1-only.html |
| Autoloader di Composer (`vendor/composer/`, file generati da Composer al momento della build) | quella di Composer usata per costruire il pacchetto | `MIT` | Copyright (c) Nils Adermann, Jordi Boggiano | `vendor/composer/LICENSE`; https://spdx.org/licenses/MIT.html |

I codici QR della verifica in due passaggi li disegna un generatore scritto per Aktora (`src/Security/QrCode.php`), non una libreria. `chillerlan/php-qrcode` serve solo ai test, per rileggere i codici, e non arriva ai siti.

## JavaScript (`public/assets/editor.js`)

L'editor di codice del pannello è un unico file costruito con esbuild da `resources/editor`. Gli avvisi qui sotto sono ripetuti anche in fondo al file.

| Componente | Versione | Licenza | Copyright |
|---|---|---|---|
| `codemirror` | 6.0.2 | `MIT` | Copyright (C) 2018-2021 by Marijn Haverbeke and others |
| `@codemirror/autocomplete` | 6.20.4 | `MIT` | Copyright (C) 2018-2021 by Marijn Haverbeke and others |
| `@codemirror/commands` | 6.11.1 | `MIT` | Copyright (C) 2018-2021 by Marijn Haverbeke and others |
| `@codemirror/lang-css` | 6.3.1 | `MIT` | Copyright (C) 2018-2021 by Marijn Haverbeke and others |
| `@codemirror/lang-html` | 6.4.12 | `MIT` | Copyright (C) 2018-2021 by Marijn Haverbeke and others |
| `@codemirror/lang-javascript` | 6.2.5 | `MIT` | Copyright (C) 2018-2021 by Marijn Haverbeke and others |
| `@codemirror/lang-json` | 6.0.2 | `MIT` | Copyright (C) 2018-2021 by Marijn Haverbeke and others |
| `@codemirror/language` | 6.13.1 | `MIT` | Copyright (C) 2018-2021 by Marijn Haverbeke and others |
| `@codemirror/lint` | 6.9.8 | `MIT` | Copyright (C) 2018-2021 by Marijn Haverbeke and others |
| `@codemirror/search` | 6.7.2 | `MIT` | Copyright (C) 2018-2021 by Marijn Haverbeke and others |
| `@codemirror/state` | 6.7.6 | `MIT` | Copyright (C) 2018-2021 by Marijn Haverbeke and others |
| `@codemirror/theme-one-dark` | 6.1.3 | `MIT` | Copyright (C) 2018-2021 by Marijn Haverbeke and others |
| `@codemirror/view` | 6.43.15 | `MIT` | Copyright (C) 2018-2021 by Marijn Haverbeke and others |
| `@lezer/common` | 1.5.5 | `MIT` | Copyright (C) 2018 by Marijn Haverbeke and others |
| `@lezer/css` | 1.3.9 | `MIT` | Copyright (C) 2018 by Marijn Haverbeke and others |
| `@lezer/highlight` | 1.2.5 | `MIT` | Copyright (C) 2018 by Marijn Haverbeke and others |
| `@lezer/html` | 1.3.13 | `MIT` | Copyright (C) 2018 by Marijn Haverbeke and others |
| `@lezer/javascript` | 1.5.6 | `MIT` | Copyright (C) 2018 by Marijn Haverbeke and others |
| `@lezer/json` | 1.0.3 | `MIT` | Copyright (C) 2020 by Marijn Haverbeke, Arun Srinivasan, and others |
| `@lezer/lr` | 1.4.12 | `MIT` | Copyright (C) 2018 by Marijn Haverbeke and others |
| `crelt` | 1.0.7 | `MIT` | Copyright (C) 2020 by Marijn Haverbeke |
| `style-mod` | 4.1.4 | `MIT` | Copyright (C) 2018 by Marijn Haverbeke and others |
| `w3c-keyname` | 2.2.8 | `MIT` | Copyright (C) 2016 by Marijn Haverbeke and others |
| `@marijn/find-cluster-break` | 1.0.4 | `MIT` | Copyright (C) 2024 by Marijn Haverbeke |

Testo della licenza MIT, uguale per tutti i pacchetti qui sopra (dal loro file `LICENSE`):

```
Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in
all copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN
THE SOFTWARE.
```

## Font

| Componente | Versione | Licenza | Copyright | Testo della licenza |
|---|---|---|---|---|
| Outfit (`public/assets/fonts/outfit-latin.woff2`, `outfit-latin-ext.woff2`) | 1.100 (dalla tabella dei nomi del font) | `OFL-1.1` | Copyright 2021 The Outfit Project Authors (https://github.com/Outfitio/Outfit-Fonts) | `public/assets/fonts/Outfit-OFL.txt`; https://openfontlicense.org |

## Non sono software di terze parti

Logo, icone e mascotte in `public/assets/brand/` sono il marchio di Aktora: non sono coperti dalla licenza del codice né da questo file.
