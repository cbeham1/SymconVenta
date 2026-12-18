# Venta Lokal für Symcon

Lokale Einbindung von **Venta-Luftbefeuchtern, -Luftwäschern und -Luftreinigern** – ohne Cloud, ohne Konto – dazu
**beliebige Luftentfeuchter** an einer schaltbaren Steckdose, mit Saisonautomatik und Hauptkachel.

![Hauptkachel](docs/tile-main.png)

| Modul | Zweck |
|---|---|
| **Venta Humidifier** | ein Venta-Gerät; die Instanz ist eine Kachel mit Knöpfen |
| **Generic Dehumidifier** | beliebiger Entfeuchter über Schaltvariable, optional Leistungsmessung (Tank voll) |
| **Venta Automation** | Saisonautomatik für alle Geräte und Hauptkachel |

<img src="docs/tile-humidifier-lw73.png" width="49%"> <img src="docs/tile-humidifier-lph60.png" width="49%">

## Geräte

| Protokoll | Geräte | Getestet |
|---|---|---|
| v0 – TCP-Port 48000 | LP60, **LPH60**, LW60(T), LW62(T), AP902/AH902/AW902 | LPH60 |
| v2 – HTTP | **LW73**/LW74, LP73/LP74 | LW73 |

Automatisch erkannt. Nicht unterstützt: reine Tuya-Cloud-Geräte (ab Ende 2024) und Protokoll v3 (AH5xx, AS1xx).

## Funktionen

* Feuchte, Temperatur, Wasserstand, Lüfter, PM2.5, Warnungen im Klartext; Modus, Ziel-Luftfeuchte, LED
* Wartung (Hygienedisk, Reinigung) mit Resttagen und Reset-Knöpfen; LW73/LW74 nur am Gerät rücksetzbar (Power 4 s → SERVICE/DISK), das Modul übernimmt die Rückstellung aus dem Gerätezähler
* Fehlwerte (255/65535) werden verworfen, Offline-Erkennung, Geräte ohne Verbindung nur alle 10 min gefragt
* Saisonautomatik: Heizung auf Winter + Außen-24-h-Mittel < 10 °C (endet > 14 °C) + Lüftung läuft →
  Tag Automatik 45 %, Nacht Schlafmodus 50 %; Schimmelschutz ab 60 %; Entfeuchter über 60 % außerhalb des Winters;
  manuelle Bedienung hat 4 h Vorrang
* Benachrichtigungen (Kachel-Push oder eigenes Skript): Wasser, Tank voll, Wartung fällig, offline
* 24-h-Feuchteverlauf in der Automatik-Kachel aus dem Archiv – nur bereits geloggte Variablen. Das Modul schaltet das Logging nie selbst ein; das Konfigurationsformular der Venta Automation zeigt nicht geloggte Variablen und bietet einen Knopf (mit Rückfrage) zum Einschalten

## Einrichtung

1. Module Store: **Venta Lokal**.
2. Je Gerät eine **Venta Humidifier** (IP-Adresse, Protokoll Automatik). **v0-Geräte (LPH60 …)** einmal freigeben: solange
   die Instanz *Freigabe am Gerät nötig* zeigt, am Gerät kurz die WLAN-Taste antippen.
3. Optional **Generic Dehumidifier** (Schaltvariable, Feuchtesensor, Leistungsmessung).
4. Eine **Venta Automation**: Geräte eintragen, Bedingungsvariablen wählen, auf eine Kachelseite legen und einschalten.

Benachrichtigungsskript: `$_IPS['ACTION']` add/remove, `EVENT`, `TITLE`, `TEXT`, `INSTANCE`, `KEY` (bei add und remove gleich;
ab 1.14 Aufruf ohne Warten, ein Rückgabewert von add wird nicht mehr zurückgegeben). Funktionen: `VENTA_SetMode`, `VENTA_SetTargetHumidity`, `VENTA_SetLED`, `VENTA_SetLEDColor`, `VENTA_ResetDisc`,
`VENTA_ResetCleaning`, `VENTA_GetState`, `VENTAD_SetPower`, `VENTAA_Update`, `VENTAA_EnableHistoryLogging`.

Durchsage-Schnittstelle v1 (ab 1.17, für Durchsage-Module wie „Infodurchsagen“): `VENTA_GetAnnouncement(id, Context)` und
`VENTAD_GetAnnouncement(id, Context)` liefern JSON `{"version":1,"source":…,"items":[{"topic","text","severity","reason"}]}` –
nur zu Erledigendes: Wasser nachfüllen / Tank voll (severity 2 = auffällig), Hygienedisk/Reinigung fällig, nicht erreichbar
(1 = Hinweis). Alles in Ordnung → `items` leer. `Context` (morning, noon, evening, now) wird nicht ausgewertet.

Die lokale Schnittstelle ist nicht dokumentiert; Grundlage sind [ha-venta](https://github.com/Michsior14/ha-venta) und
eigene Tests. v0-Geräte übernehmen nur ein Feld je Befehl (erledigt das Modul).

Venta ist eine Marke der Venta-Luftwäscher GmbH; keine Verbindung zu Venta.

## Spenden

Falls dir das Modul gefällt und du dich bedanken möchtest, freue ich mich über eine kleine Spende – völlig freiwillig, ohne Anspruch auf Gegenleistung oder Support.

[☕ Spenden via PayPal](https://www.paypal.com/donate/?hosted_button_id=ZKZCWLUTWKTCQ)

## Lizenz

Kostenlos für die private, nicht kommerzielle Nutzung: [CC BY-NC-SA 4.0](https://creativecommons.org/licenses/by-nc-sa/4.0/) (Namensnennung, nicht kommerziell, Weitergabe unter gleichen Bedingungen). Gewerbliche Nutzung nur nach Absprache. Bereits veröffentlichte ältere Versionen bleiben unter der MIT-Lizenz.
