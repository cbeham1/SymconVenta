# Venta Lokal for Symcon

Local integration of **Venta humidifiers, air washers and air purifiers** – no cloud, no account – plus **any dehumidifier**
on a switchable plug, with a season automation and a main tile. **Deutsch:** [README.de.md](README.de.md)

Main tile (example data):

![Main tile](docs/tile-automation.png)

| Module | Purpose |
|---|---|
| **Venta Humidifier** | one Venta device; the instance is a tile with buttons |
| **Generic Dehumidifier** | any dehumidifier via a switch variable, optional power measurement (tank full) |
| **Venta Automation** | season automation for all devices and the main tile |

<img src="docs/tile-humidifier-lw73.png" width="49%"> <img src="docs/tile-humidifier-lph60.png" width="49%">

Device tile of an LW73 with standby, target humidity 60 % and LED color (example data):

<img src="docs/tile-humidifier-standby.png" width="60%">

## Requirements

* Symcon 7.1 or newer

## Devices

| Protocol | Devices | Tested |
|---|---|---|
| v0 – TCP port 48000 | LP60, **LPH60**, LW60(T), LW62(T), AP902/AH902/AW902 | LPH60 |
| v2 – HTTP | **LW73**/LW74, LP73/LP74 | LW73 |

Detected automatically. Not supported: Tuya-cloud-only devices (from late 2024) and protocol v3 (AH5xx, AS1xx).

## Features

* Humidity, temperature, water level, fan, PM2.5, warnings in plain text; mode, target humidity (40–60 % in the tile), LED (LW73/LW74, LP73/LP74 also with color)
* **Standby per device** (variable and button in the device tile): switches the device off and keeps it off – the season automation does not
  switch it on until standby is switched off or the device is switched on by hand; no offline message in standby
* Maintenance (hygiene disc, cleaning) with remaining days and reset buttons; LW73/LW74 can only be reset at the device (Power 4 s → SERVICE/DISK), the module takes the reset over from the device counter
* Error values (255/65535) are discarded, offline detection, offline devices asked only every 10 min
* Season automation: heating in winter mode + 24 h outdoor mean < 10 °C (ends > 14 °C) + ventilation running →
  day automatic 45 %, night sleep 50 %; mould protection from 60 %; dehumidifiers on above 60 % outside the season;
  manual operation has priority for 4 h
* **Day/night** by your own variable or by **switching times** ("Day starts at" / "Night starts at", default 7:00 / 21:00) – adjustable in the
  main tile or as variables; without a day/night variable the switching times always apply
* Notifications (tile push or own script): water, tank full, maintenance due, offline
* 24 h humidity charts in the automation tile from the archive – only variables that are already logged. The module never switches logging on by itself; the configuration form of Venta Automation lists the variables that are not logged and offers a button (with confirmation) to switch it on

## Setup

1. Module Store: **Venta Lokal**.
2. One **Venta Humidifier** per device (IP address, protocol automatic). **v0 devices (LPH60 …)** must be authorized once:
   while the instance shows *Authorization on the device required*, briefly tap the WLAN key on the device.
3. Optional **Generic Dehumidifier** (switch variable, humidity sensor, power measurement).
4. One **Venta Automation**: add the devices, select the condition variables, put it on a tile page and switch it on.

Notification script: `$_IPS['ACTION']` add/remove, `EVENT`, `TITLE`, `TEXT`, `INSTANCE`, `KEY` (same for add and remove;
since 1.14 the script is called without waiting, so a return value of add is no longer passed back). Functions: `VENTA_SetMode`, `VENTA_SetTargetHumidity`, `VENTA_SetLED`, `VENTA_SetLEDColor`, `VENTA_SetStandby`, `VENTA_ResetDisc`,
`VENTA_ResetCleaning`, `VENTA_GetState`, `VENTAD_SetPower`, `VENTAA_Update`, `VENTAA_EnableHistoryLogging`.

Announcement interface v1 (from 1.17, for announcement modules such as "Info Announcements"): `VENTA_GetAnnouncement(id, Context)` and
`VENTAD_GetAnnouncement(id, Context)` return JSON `{"version":1,"source":…,"items":[{"topic","text","severity","reason"}]}` –
only things to do: refill water / tank full (severity 2 = alert), hygiene disc/cleaning due, not reachable (1 = notice).
All fine → `items` is empty. `Context` (morning, noon, evening, now) is not evaluated.

The local interface is undocumented; based on [ha-venta](https://github.com/Michsior14/ha-venta) and own tests. v0 devices
accept only one field per command (handled by the module).

## Changelog

* 1.29 – season automation: own values per humidifier (target day/night, mould protection limit, lead time before the night, night mode sleep/automatic/level 1–3, target limit in frost); fix: the button for switching on logging ended with an error
* 1.28 – LPH60 (protocol v0): settings the device has not taken over (e.g. sleep mode) are sent again, up to three times
* 1.27 – device tile: target humidity 60 % selectable
* 1.26 – season automation: before showing "command pending" the device is read once more; no stale hint any more when the command was already applied
* 1.25 – LED color for LW73/LW74 and LP73/LP74 (variable LED color, color field in the device tile; the device takes 0–100 % per channel, the module scales)
* 1.24 – logging is no longer switched on automatically: charts only use variables that are already logged; hint and button (with confirmation) in the configuration form of Venta Automation (`VENTAA_EnableHistoryLogging`)
* 1.23 – minimum version Symcon 7.1
* 1.22 – standby per device instead of central, season tile tidied up
* 1.21 – switching times for day/night
* 1.20 – due dates with "1 day" and "due today"
* 1.18/1.19 – license CC BY-NC-SA 4.0, donation button
* 1.17 – announcement interface `VENTA_GetAnnouncement` / `VENTAD_GetAnnouncement` for announcement modules
* 1.15/1.16 – LW73/LW74: maintenance reset at the device is taken over from the device counter, also if it was done before the installation
* 1.14 – offline warning in the log only after 15 min and only if the device should be on (not when switched off, e.g. by the absence logic); message when reachable again; notification script called asynchronously (never blocks) with `KEY` (instance-event) for add/remove
* 1.13 – charts with a fixed scale 20–70 %rF; invalid archive values (0/-1 while a device delivered nothing) are skipped
* 1.12 – one chart per room side by side (common scale); the room sensor configured at the device has priority (main line), the humidity measured at the device is shown as a thin dashed line; (1.24: only logged variables)
* 1.11 – main tile of the automation shows the room humidity of all devices of the last 24 h as a chart instead of the device cards (archive, 5-minute averages)
* 1.10 – v0 devices (LPH60): a command without confirmation is read back; "Command failed" only if the device state really differs
* 1.9 – no device polling and no notification scripts while Symcon starts or shuts down (a timer waiting for a notification script blocked the shutdown)
* 1.4 – redesigned tiles: humidity gauge with comfort band and target marker, value grid with icons, boxed maintenance block, humidity bars in the main and dehumidifier tile
* 1.3 – tiles leave room for the tile title, spread over the full height; LED variable for v2 devices before the first contact
* 1.2 – reset buttons and maintenance intervals as variables
* 1.1 – main tile, Generic Dehumidifier, air purifiers, warnings in plain text
* 1.0 – first version

Venta is a trademark of Venta-Luftwäscher GmbH; not affiliated with Venta.

## Donation

If you like the module and want to say thanks, I'd be happy about a small donation – completely voluntary, with no claim to anything in return or to support.

[☕ Donate via PayPal](https://www.paypal.com/donate/?hosted_button_id=ZKZCWLUTWKTCQ)

## License

Free for private, non-commercial use: [CC BY-NC-SA 4.0](https://creativecommons.org/licenses/by-nc-sa/4.0/) (attribution, non-commercial, share alike). Commercial use only by arrangement with the author. Versions released before this change remain available under the MIT License.
