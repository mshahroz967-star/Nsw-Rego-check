# Deutsche Bahn Fahrplan für WordPress

WordPress-Plugin für eine Fahrplan-Website. Es zeigt Abfahrten, Ankünfte und Direktverbindungen in Beiträgen und Seiten.

bahn.de verbietet automatisiertes Auslesen der Website. Das Plugin nutzt deshalb die offiziellen Marketplace-APIs **OpenBoards** (Bahnhofstafeln mit Soll- und Echtzeit) und **StaDa** (Bahnhofssuche). Umsteigeverbindungen und Tickets verlinken auf [bahn.de](https://www.bahn.de/).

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
3. Mit derselben App **OpenBoards** und **StaDa - Station Data** abonnieren.
4. Client-ID und API-Key unter **Einstellungen → DB Fahrplan** speichern.

Eine App reicht für beide Produkte. Die Zugangsdaten gehören nur in die WordPress-Einstellungen, nicht in Chat oder Beiträge.

OpenBoards liefert Abfahrts- und Ankunftstafeln per `POST /departures` und `POST /arrivals`. StaDa liefert die Bahnhofsliste inklusive EVA-Nummern. Weil StaDa nur selten aufgerufen werden darf, speichert das Plugin den Katalog einen Tag und sucht lokal. Bahnhofstafeln werden kurz zwischengespeichert.

## Shortcodes

| Shortcode | Zweck |
| --- | --- |
| `[db_fahrplan]` | Verbindungssuche, Abfahrt und Ankunft |
| `[db_fahrplan mode="departures" station="Berlin Hbf"]` | Widget startet auf der Abfahrtstafel |
| `[db_fahrplan from="München Hbf" to="Berlin Hbf" limit="6"]` | Vorbelegte Verbindungssuche |
| `[db_abfahrten station="Hamburg Hbf" limit="10"]` | Kompakte Abfahrtstafel |

WordPress führt PHP in Beiträgen nicht aus. Der Shortcode ist der vorgesehene Weg, das Widget einzubetten.

## PHP-Snippet für Insert PHP Code Snippet

Wenn das Fahrplan-Plugin nicht verwendet werden soll, kann dieselbe Anzeige als PHP-Snippet laufen.

1. Plugin **Insert PHP Code Snippet** installieren und aktivieren.
2. **XYZ PHP Code → Add New PHP Code Snippet** öffnen.
3. Tracking name: `db-fahrplan`
4. Den Inhalt von `snippets/db-fahrplan-snippet.php` einfügen. Keine öffnenden oder schließenden PHP-Tags ergänzen.
5. Für Live-Zeiten Client-ID und API-Key oben im Snippet eintragen. Leer lassen zeigt Demo-Daten.
6. Snippet speichern und in Beitrag oder Seite einfügen:

```text
[xyz-ips snippet="db-fahrplan"]
```

Die Zugangsdaten gehören in das Snippet im WordPress-Admin, nicht in den Beitragstext.

## Was angezeigt wird

- Abfahrts- und Ankunftstafeln mit Sollzeit, Prognose, Gleiswechsel und Ausfällen
- Direktverbindungen, wenn derselbe Zug am Start abfährt und am Ziel ankommt
- Link zur vollständigen Suche auf bahn.de, inklusive Umstiegen

## Tests

```bash
php tests/run.php
php tests/snippet.php
```

## Lizenz

Plugin-Code: GPL-2.0-or-later.

StaDa-Daten: Deutsche Bahn AG, [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/).

OpenBoards-Tafeln: Deutsche Bahn AG, Nutzung gemäß den Bedingungen im DB API Marketplace.
