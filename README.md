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

## Eigene Erweiterungen (Formular)

| Bereich | Zweck |
|---|---|
| Zusätzliche Variablen | beliebige Variable in „Allgemein“, bei einem Gerät oder als neue Gerätekarte; z. B. die gemessene Ladeleistung als „Aktueller Verbrauch“ |
| Geräte anpassen | Anzeigename, Symbol, Maximalleistung, ausblenden |
| Überschuss / verfügbare Leistung | automatisch aus dem Optimierer, eigene Variable oder aus |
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
