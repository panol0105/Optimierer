# Energieoptimierer Kachel

Kachel für die Symcon-Instanz **Energieverbrauch Optimierer** (neuerer Name: **Energie Manager**).
Optik wie das Modul Energieverteilung: Poppins, weiße Karten, Statusfarben Grün, Gelb und Rot.

![Desktop](Vorschau_Desktop.png)

## Voraussetzungen

- Symcon ab 7.1 und die Kachel-Visualisierung
- eine eingerichtete Instanz Energieverbrauch Optimierer / Energie Manager
- Archive Control, wenn Verläufe im Popup gewünscht sind
- Schrift Poppins unter `webfront/user/fonts/` (wie bei der Energieverteilung) oder im Formular Google Fonts bzw. Arial wählen

## Installation

1. Ordner `SymconEnergieoptimierer` in das Modulverzeichnis von Symcon kopieren (z. B. `/var/lib/symcon/modules/`)
   oder als Git-Repository über **Module Control** hinzufügen. Beim Kopieren Symcon danach neu starten.
2. Instanz **EnergieoptimiererKachel** anlegen. Der Optimierer wird automatisch gefunden; bei mehreren im Formular auswählen.
3. In der Kachel-Visualisierung eine Kachel mit dieser Instanz hinzufügen und groß ziehen.

## Automatische Erweiterung

Es gibt keine feste Geräteliste. Das Modul liest alles, was unter der Optimierer-Instanz liegt:

- **Gerät und Funktion** kommen aus dem Namen: `Heizstab (Modus)` = Gerät „Heizstab“, Funktion „Modus“.
  Zusätzlich zählt die Variablen-ID im Ident, damit umbenannte Variablen beim richtigen Gerät bleiben.
- **Das Bedienelement** folgt aus Darstellung oder Profil: Auswahl, Schalter, Regler, Uhrzeit, Dauer, Zahl, Text, Datei.
- **Unbekannte neue Funktionen** erscheinen als eigene Zeile in der Karte des Geräts.
- **Alles ohne Gerät** (z. B. PMin nach §14a) steht in der Karte „Allgemein“.

Neue, umbenannte oder gelöschte Einträge werden sofort übernommen, spätestens nach 60 Sekunden.
Was im Objektbaum versteckt ist, bleibt auch in der Kachel ausgeblendet (im Formular umschaltbar).

## Wallboxen

Bei Ladepunkten zeigt die Kachel zusätzlich die Werte der Wallbox selbst:

- **Karte „Ladepunkte“:** Überblick aller Wallboxen mit Zustand (Frei, Angeschlossen, Lädt, Störung) und tatsächlicher Leistung
- **Gerätekarte:** Auto angeschlossen ja/nein, tatsächliche Ladeleistung neben dem Sollwert, Strom und Spannung je Phase,
  Energie, Ladezeit und mittlere Leistung des Ladevorgangs, letzter Ladeabbruch
- **Popup:** alle Werte der Wallbox-Instanz und der Verlauf der gemessenen Leistung

Die Wallbox wird automatisch gefunden: Es ist die Instanz, unter der die vom Optimierer geschaltete Variable liegt.
Falls das nicht passt, unter **Geräte anpassen** die Wallbox-Instanz eintragen. Die Werte werden nur angezeigt, nicht geschaltet.

„Lädt“ gilt ab 100 W gemessener Leistung. Ob ein Auto angeschlossen ist, liest das Modul aus dem Statustext der Wallbox.
Das Formular zeigt unten unter **Deutung der Wallbox-Status**, wie jeder Text verstanden wird; Abweichungen unter **Wallbox und Heizstab** zuordnen.
Unklare Texte zeigt die Kachel unverändert an. Ohne Auto stehen die Ladewerte unter „Letzter Ladevorgang“.

## Ladehistorie

„Ladehistorie“ in der Karte „Ladepunkte“ zeigt alle Wallboxen, der Knopf in der Gerätekarte nur diese eine:
Stunde, Tag, Woche, Monat und Jahr mit Energie je Abschnitt, Liste der Ladevorgänge und CSV-Export.

- Grundlage ist die **archivierte gemessene Leistung** der Wallbox. Die Historie reicht deshalb so weit zurück wie das Archiv.
- Ein Ladevorgang beginnt ab 100 W. Pausen bis 30 Minuten zählen zum selben Vorgang (im Formular einstellbar).
- Ist zusätzlich „Status Ladestation“ archiviert, beginnt ein neuer Vorgang erst, wenn das Auto abgesteckt war.
- Woche und Monat zählen jeden Vorgang einmal, und zwar bei seinem Beginn. Im Jahr gibt es nur Monatswerte.
- Die Energie ist aus der Leistung berechnet und kann leicht vom Zähler der Wallbox abweichen. Für eine Abrechnung ist sie nicht gedacht.

## Heizstab

- **Karte:** Zustand (heizt, heizt nicht, reagiert nicht), Temperaturen, Stufe, Zählerstand, Diagnose sowie Energie
  dieser Stunde, heute, dieser Woche und dieses Monats
- **Historie:** Stunde, Tag, Woche, Monat und Jahr mit Energie, Laufzeit, Heizvorgängen, Leistung, Boilertemperatur und Stufe

Die Werte kommen aus dem Ordner, in dem die Variablen des Heizstabs liegen (Name enthält z. B. „Heizstab“).
Neue Variablen in diesem Ordner erscheinen automatisch. „Heizt“ gilt ab 30 W gemessener Leistung.
Die Energieübersicht wird alle fünf Minuten neu berechnet.

## Eigene Erweiterungen (Formular)

| Bereich | Zweck |
|---|---|
| Zusätzliche Variablen | beliebige Variable in „Allgemein“, bei einem Gerät oder als neue Gerätekarte; z. B. ein eigener Leistungsmesser als „Aktueller Verbrauch“ |
| Geräte anpassen | Anzeigename, Symbol, Maximalleistung, ausblenden |
| Überschuss / verfügbare Leistung | automatisch aus dem Optimierer, eigene Variable oder aus |
| Wallbox und Heizstab | Gerätewerte ein/aus, Pausenlänge der Ladehistorie, Statustexte zuordnen |
| Bedienung erlauben | aus = reine Anzeige |

Unten im Formular steht unter **Erkannte Geräte und Variablen**, was eingelesen wurde.

## Bedienung

- Modus, Priorität, Regler und Schalter wirken direkt auf die Variablen des Optimierers.
- Klick auf den Kopf einer Karte mit ⤢ öffnet Details und Verläufe (Tag, Woche, Monat). Verläufe gibt es nur für archivierte Variablen.
- Das Protokoll zu Einschränkungen öffnet als Tabelle und lässt sich herunterladen.
- **Uhrzeiten** werden als nächster Zeitpunkt mit dieser Uhrzeit gespeichert (heute oder morgen).
- **Dauer** wird in Minuten eingegeben und in Sekunden gespeichert.

## Farben

Balken = Leistung / Maximalleistung. Grün: in Ordnung. Gelb: Bedingung nicht erfüllt. Rot: Gerät gestört („Gerät nicht reagiert“).
Ohne Messwert zeigt die Karte den Sollwert und kennzeichnet ihn mit „nicht gemessen“.
