# Tredjepartsbibliotek och licenser

Alla inkluderade tredjepartsbibliotek i detta förråd är kontrollerade mot **AGPL-3.0-or-later**.

- **PHP-bibliotek:** ligger i `fullmakt/vendor/`.
- **JavaScript-bibliotek:** ligger som statiska kopior i `assets/vendor/`.

| Paket | Version | Licens | Förenlig med AGPL-3.0-or-later | Används till |
|---|---|---|---|---|
| `sabre/vobject` | 4.6.1 | BSD-3-Clause | Ja | ICS-prenumeration och vCard |
| `sabre/xml` | 4.0.7 | BSD-3-Clause | Ja | Beroende till `sabre/vobject` |
| `sabre/uri` | 3.0.3 | BSD-3-Clause | Ja | Beroende till `sabre/vobject` |
| `giggsey/libphonenumber-for-php-lite` | 8.13.35 | Apache-2.0 | Ja (Apache-2.0 är förenlig med GPLv3/AGPLv3) | Normalisering av telefonnummer |
| `symfony/polyfill-mbstring` | 1.44.1 | MIT | Ja | Beroende till `libphonenumber` |
| `fpdf` (`fullmakt/vendor/fpdf/`) | 1.8x | FPDF License (permissiv) | Ja (se `fullmakt/vendor/fpdf/license.txt` och `NOTICE`) | Generering av PDF-dokument |
| `fpdi` (`fullmakt/vendor/fpdi/`) | 2.x | MIT | Ja | Import och redigering av befintliga PDF-sidor vid e-signering |
| `chrono-node` (`assets/vendor/chrono/`) | 2.10.3 | MIT | Ja | Svenska datumuttryck i webbläsaren (`assets/js/datum_sv.js`) |
| `pdf.js` (`assets/vendor/pdfjs/`) | 3.11.174 | Apache-2.0 | Ja | Fältplaceraren för e-signering (`assets/js/esign_place.js`) |
| `GrapesJS` + `grapesjs-preset-newsletter` (`assets/vendor/grapesjs/`) | 0.23.9 / 1.0.2 | BSD-3-Clause | Ja | Nyhetsbrevseditorn (`assets/js/utskick-design.js`) |
| `jsPDF` (`assets/vendor/jspdf/`) | 2.5.1 | MIT | Ja (se `assets/vendor/jspdf/LICENSE.txt`) | PDF-export i webbläsaren |
