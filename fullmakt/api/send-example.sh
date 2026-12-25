#!/bin/sh
# Skapa en testdokument-länk (ersätt nyckel om du bytt från change-me).
# curl -sS -X POST 'https://flowstack.example.test/fullmakt/api/create.php' \
#   -H 'Content-Type: application/json' \
#   -H 'X-Fullmakt-Key: <DIN_NYCKEL>' \
#   -d '{
#     "namn": "Anna Andersson",
#     "personnummer": "19800101-1234",
#     "telefon": "070-174 06 05",
#     "epost": "kontakt@example.com",
#     "adress": "Testvägen 1",
#     "postnummer": "111 22",
#     "ort": "Exempelstad",
#     "typ": "privatperson"
#   }'
echo "Se kommentarerna i denna fil för curl-exemplet."
