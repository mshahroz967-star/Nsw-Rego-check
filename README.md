# Deutsche Bahn Fahrplan für WordPress

WordPress-Plugin für eine Fahrplan-Website. Es zeigt Abfahrten, Ankünfte und Direktverbindungen in Beiträgen und Seiten.

bahn.de verbietet automatisiertes Auslesen der Website. Das Plugin nutzt deshalb die offizielle **DB Timetables API** (Bahnhofstafeln, Echtzeitänderungen, Creative Commons BY 4.0). Umsteigeverbindungen und Tickets verlinken auf [bahn.de](https://www.bahn.de/).

## Installation

1. Ordner `deutsche-bahn-fahrplan` nach `wp-content/plugins/` kopieren.
2. Plugin **Deutsche Bahn Fahrplan** aktivieren.
3. Unter **Einstellungen → DB Fahrplan** die Zugangsdaten eintragen.
4. Shortcode in einen Beitrag oder eine Seite einfügen:

```text
[db_fahrplan]
```

Ohne API-Schlüssel läuft das Widget mit Demo-Daten, damit Layout und Suche sofort sichtbar sind.

## API-Schlüssel

1. Konto im [DB API Marketplace](https://developers.deutschebahn.com/db-api-marketplace/) anlegen.
2. Eine App erstellen. Client-ID und API-Key notieren.
3. Das Produkt **Timetables** im Free-Plan abonnieren.
4. Client-ID und API-Key unter **Einstellungen → DB Fahrplan** speichern.

Die Timetables API liefert Soll-Fahrplan und bekannte Änderungen je Bahnhof. Das Free-Kontingent liegt bei 60 Aufrufen pro Minute. Das Plugin cached Stationssuchen, Stunden-Scheiben und Änderungsmeldungen.

## Shortcodes

| Shortcode | Zweck |
| --- | --- |
| `[db_fahrplan]` | Verbindungssuche, Abfahrt und Ankunft |
| `[db_fahrplan mode="departures" station="Berlin Hbf"]` | Widget startet auf der Abfahrtstafel |
| `[db_fahrplan from="München Hbf" to="Berlin Hbf" limit="6"]` | Vorbelegte Verbindungssuche |
| `[db_abfahrten station="Hamburg Hbf" limit="10"]` | Kompakte Abfahrtstafel |

WordPress führt PHP in Beiträgen nicht aus. Der Shortcode ist der vorgesehene Weg, das Widget einzubetten.

## Was angezeigt wird

- Abfahrts- und Ankunftstafeln mit Sollzeit, Prognose, Gleiswechsel und Ausfällen
- Direktverbindungen, wenn derselbe Zug am Start abfährt und am Ziel ankommt
- Link zur vollständigen Suche auf bahn.de, inklusive Umstiegen

## Tests

```bash
php tests/run.php
```

## Lizenz

Plugin-Code: GPL-2.0-or-later.

Fahrplandaten der Live-API: Deutsche Bahn AG, [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/).
