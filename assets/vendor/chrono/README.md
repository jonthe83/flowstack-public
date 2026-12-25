# chrono-node (vendrad kopia)

- **Version:** chrono-node 2.10.3 (npm, senaste 2.x vid incheckningen 13/12 2026)
- **Källa:** npm-paketet `chrono-node@2.10.3`, tarball sha256 `3840e2cba43f1d865a30a9ac2191991e4f1467290e888a8e2312155895b86f0d`
- **Licens:** MIT (`LICENSE`, Copyright (c) 2014 Wanasit Tanakitrungruang). Förenlig med AGPL-3.0.
- **Fil:** `chrono.min.js`, sha256 `de38bc0bb5e18de751e1108e9e89ee79129f08bfdfd7ce46b42bbe3556541ff4`
- **Vad:** IIFE med global `chrono`. Bara engelska locale (`chrono.en`, `chrono.casual`, `chrono.strict`) bundlad. Används som fallback i `assets/js/datum_sv.js`. Servern använder den inte.

## Byggkommando

Byggt utanför repot (i `/tmp/chrono-dl`, npm-paketet packas upp där). Entry-filen `/tmp/chrono-build/entry.mjs`:

```js
export { en, casual, strict } from '/tmp/chrono-dl/pkg/package/dist/esm/index.js';
```

```sh
cd /tmp/chrono-dl && npm i esbuild@0.28.2 && ./node_modules/.bin/esbuild /tmp/chrono-build/entry.mjs \
  --bundle --format=iife --global-name=chrono --minify --platform=browser --target=es2019 \
  --legal-comments=none --outfile=out/chrono.min.js
```

Uppdatering: ny version i npm, bygg om med samma kommando, uppdatera versionen, sha256 och LICENSE här och i `docs/bibliotek-licenser.md`.
