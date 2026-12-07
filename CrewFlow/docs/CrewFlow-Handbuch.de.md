# CrewFlow – Handbuch (Deutsch)

CrewFlow ist eine mandantenfähige Software zur **Personaleinsatzplanung**: Ein Unternehmen legt Events und Schichten an, weist Mitarbeitende zu, die Mitarbeitenden bestätigen ihren Einsatz in einer eigenen App, tragen nach dem Einsatz ihre Arbeitszeiten ein – und das Büro prüft die Stunden und rechnet ab.

Dieses Handbuch richtet sich an zwei Gruppen:

- **Büro / Disposition (Admin-Panel)** – Kapitel 3 bis 6
- **Mitarbeitende (Worker-Portal)** – Kapitel 7
- **Technische Einrichtung** – Kapitel 2

> **Hinweis zur Oberfläche:** Die Bedienelemente der Software sind derzeit englisch beschriftet. In diesem Handbuch stehen die Bezeichnungen deshalb in `Code-Schrift`, die Erklärung ist auf Deutsch.

## Inhalt

1. [Überblick](#1-überblick)
2. [Installation und Start (technisch)](#2-installation-und-start-technisch)
3. [Anmeldung und Rollen](#3-anmeldung-und-rollen)
4. [Admin-Panel: Mitarbeitende verwalten](#4-admin-panel-mitarbeitende-verwalten)
5. [Admin-Panel: Events und Schichten](#5-admin-panel-events-und-schichten)
6. [Admin-Panel: Abrechnung (Accounting)](#6-admin-panel-abrechnung-accounting)
7. [Die App für Mitarbeitende](#7-die-app-für-mitarbeitende)
8. [Typischer Ablauf von A bis Z](#8-typischer-ablauf-von-a-bis-z)
9. [Häufige Fragen und Probleme](#9-häufige-fragen-und-probleme)

---

## 1. Überblick

CrewFlow besteht aus drei Teilen:

| Teil | Zweck | Adresse beim lokalen Testen |
|---|---|---|
| **`crewflow`** (Backend, Laravel) | Datenhaltung, Regeln, Schnittstelle (API) | `http://<firmencode>.crewflow.localhost:8000` |
| **`admin-panel`** (Vue) | Web-Oberfläche für Büro und Disposition | `http://localhost:5173` |
| **`worker-portal`** (Vue) | Web-App für Mitarbeitende (für das Handy gebaut) | `http://localhost:5174` |

**Mandantenfähig** heißt: Jede Firma hat eine eigene, getrennte Datenbank und einen eigenen **Firmencode** (z. B. `guardian-security-five`). Der Firmencode ist Teil der Adresse und wird bei jeder Anmeldung abgefragt.

Wichtige Begriffe:

| Begriff | Bedeutung |
|---|---|
| **Event** | Ein Auftrag oder eine Veranstaltung (z. B. „Messe Frankfurt“). Ein Event hat einen oder mehrere Tage. |
| **Schicht (Shift)** | Ein Einsatz an einem Tag mit Start- und Endzeit. Pro Gruppe/Rolle eines Events gibt es je Tag eine Schicht. |
| **Gruppe / Rolle** | Eine Aufgabe innerhalb des Events (z. B. „Service“, „Logistik“) mit eigener Personenzahl, eigenem Stundensatz und eigenen Anforderungen. |
| **Zuweisung (Assignment)** | Die Verbindung „Person ↔ Schicht“. |
| **Arbeitsbestätigung** | Die Arbeitszeit, die eine Person nach dem Einsatz einträgt (Start, Ende, Pause, optional ein unterschriebenes Dokument). |
| **Freigabe** | Das Büro bestätigt die Stunden. Erst danach zählen sie für Lohn und Kundenabrechnung. |

---

## 2. Installation und Start (technisch)

Dieses Kapitel ist nur für die Person, die das System aufsetzt. Büro und Mitarbeitende können es überspringen.

### Voraussetzungen

- PHP (passend zu Laravel 13) und Composer
- Node.js und npm
- Standardmäßig SQLite (kein eigener Datenbankserver nötig); MySQL/PostgreSQL sind über die `.env` möglich
- Unter Windows empfohlen: **WSL (Ubuntu)**

### Backend (`crewflow`)

```bash
cd crewflow
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate                 # zentrale Datenbank (Firmen, Pläne, ...)
php artisan db:seed --class="Modules\Tenancy\Database\Seeders\TenancyDatabaseSeeder"   # Standard-Pläne
php artisan tenants:migrate         # Datenbanken aller Firmen (nach jedem Update erneut ausführen)
php artisan serve                   # läuft auf Port 8000
```

- Eine neue Firma wird über die öffentliche Schnittstelle `POST /api/companies/register` angelegt. Dabei entstehen Mandant, Datenbank, Standardrollen und der erste Firmen-Admin. Details stehen in `Modules/Tenancy/README.md`.
- Zum Testen ohne Mailserver: In der `.env` `MAIL_MAILER=log` setzen. E-Mails (z. B. Einladungslinks) stehen dann in `storage/logs/laravel.log`.

### Hintergrundprozesse (wichtig für Erinnerungen und E-Mails)

Damit **Erinnerungen** und **Benachrichtigungen** automatisch gesendet werden, müssen zwei Dinge laufen:

```bash
php artisan schedule:work           # Zeitplaner (auf einem Server stattdessen: Cronjob mit "php artisan schedule:run" jede Minute)
php artisan queue:work              # Warteschlange (E-Mail-Versand)
```

### Admin-Panel und Worker-Portal

```bash
cd admin-panel
npm install
cp .env.example .env
npm run dev                         # http://localhost:5173

cd ../worker-portal
npm install
cp .env.example .env
npm run dev -- --port 5174          # http://localhost:5174
```

Der Port **5174** für das Worker-Portal ist wichtig: Einladungslinks aus dem Backend verweisen standardmäßig darauf (`WORKER_PORTAL_URL`).

In der `.env` der beiden Oberflächen steht `VITE_API_ROOT_DOMAIN` (Standard: `crewflow.localhost:8000`). Nur ändern, wenn das Backend woanders läuft.

---

## 3. Anmeldung und Rollen

### Anmeldung im Admin-Panel

Auf der Anmeldeseite werden drei Angaben benötigt:

1. **Company code** (Firmencode)
2. **E-Mail**
3. **Passwort**

Über `Forgot password` kann ein neues Passwort angefordert werden.

### Rollen

Was eine Person sehen und tun darf, bestimmen ihre Rollen.

- **Company Admin** – darf alles.
- **Dispatcher (Disposition)** – plant Events und weist Mitarbeitende zu.
- **Worker (Mitarbeitende)** – nutzen ausschließlich das Worker-Portal.

**`Users`** zeigt alle registrierten Benutzer mit Nummer, Name, E-Mail und Rollen. Über die Suche finden Sie Personen nach Name, E-Mail oder Personalnummer. In der Spalte `Grant role` wählen Sie eine Rolle und klicken auf `Add`; mit dem `×` an der Rolle entziehen Sie sie wieder.

![Users: Benutzer und ihre Rollen](images/users.png)

**`User settings`** legt fest, was jede Rolle darf. Die drei Systemrollen (`Company Admin`, `Dispatcher`, `Worker`) tragen die Markierung `System` und können nicht gelöscht werden; über `Manage` ändern Sie ihre Berechtigungen. Darunter erstellen Sie unter `New role` eigene Rollen (z. B. „Regional Supervisor“): Name eingeben, die gewünschten Berechtigungen anhaken (z. B. `shifts.create`, `shifts.dispatch`, `documents.review`, `users.manage`) und `Create role` klicken. Rollen sind frei kombinierbar.

![User settings: Rollen und Berechtigungen](images/user-settings.png)

### Einstellungen im Admin-Panel

Die Einstellungen sind **nach Bereichen getrennt**. Jeder Menüpunkt mit „settings“ im Namen regelt genau einen Bereich:

| Menüpunkt | Was dort eingestellt wird |
|---|---|
| `Event settings` | Skills (mit Unterbereichen), Rollen, Arten des Einsatzorts, Team-Chats – siehe [Kapitel 5](#event-settings) |
| `Worker settings` | Zusätzliche Fragen und Dokumenttypen für Mitarbeitende – siehe [Kapitel 4](#worker-settings-eigene-felder-und-dokumenttypen) |
| `Accounting settings` | Einstellungen zur Abrechnung – derzeit noch ohne Inhalt |
| `User settings` | Rollen und Berechtigungen der Büro-Benutzer (siehe oben) |

Allgemeine Einstellungen zum Aussehen (Farbe, Hintergrund, Schriftart) gibt es derzeit weder im Admin-Panel noch in der App.

---

## 4. Admin-Panel: Mitarbeitende verwalten

### Mitarbeitende einladen

`Workers` → **Invite worker**. Es genügt die E-Mail-Adresse. Die Person erhält einen Link, setzt Name, Telefonnummer und Passwort selbst und ist danach im Worker-Portal angemeldet.

Der ältere Weg `Add worker` legt ein Profil manuell an (z. B. zum Übernehmen vorhandener Daten).

### Mitarbeitende finden

Die Liste `Workers` ist ein Suchverzeichnis: Sie sehen, wer qualifiziert ist, zur richtigen Niederlassung gehört und **zu einem bestimmten Tag und einer Uhrzeit frei** ist. Der Filter `Assignable right now` zeigt nur Personen, die tatsächlich zugewiesen werden dürfen (aktiv, gültige Arbeitserlaubnis, laufender Vertrag).

Folgende Filter stehen zur Verfügung: Suche (Name, E-Mail, Personalnummer), Qualifikation, Niederlassung (`branch`), Arbeitszeitmodell, Status der Arbeitserlaubnis, `Works night shifts` (arbeitet nachts), `Documents changed by worker` (Mitarbeitende haben Dokumente geändert) sowie Datum und Uhrzeit für „frei zu diesem Zeitpunkt“.

In der Liste steht neben dem Namen die Personalnummer. Der Hinweis `Not assignable` zeigt, dass die Person im Moment nicht zugewiesen werden kann. Rechts steht, ob sie **diese Woche** verfügbar ist (`Available` oder `No availability`). Ein Klick auf die Zeile öffnet die Wochenverfügbarkeit.

![Workers: Suchen und Filtern](images/workers-list.png)

### Mitarbeiterakte (Detailseite)

Ein Klick auf eine Person öffnet die Akte mit fünf Reitern:

| Reiter | Inhalt |
|---|---|
| `Profile` | Persönliche Daten, Adresse, Bankdaten, Arbeitserlaubnis |
| `Employment` | Beschäftigungsverhältnis (Status, Niederlassung, Personalnummer, Nachtschicht-Präferenz) |
| `Skills` | Qualifikationen und Fähigkeiten, ggf. mit Gültigkeitsdatum |
| `Documents` | Hochgeladene Dokumente mit `View`, `Download`, `Approve`, `Reject` |
| `Contracts` | Vollständige Vertragshistorie; neuen Vertrag anlegen |

Dateien werden beim Herunterladen automatisch benannt: `{Dokumenttyp}.{Name}.{Datum}.{Endung}`.

### Worker settings (eigene Felder und Dokumenttypen)

Unter `Worker settings` bestimmen Sie, was Mitarbeitende zusätzlich zu den festen Angaben beantworten und hochladen müssen. Die Reiter entsprechen den Bereichen in der App der Mitarbeitenden:

| Reiter | Inhalt |
|---|---|
| `Questions` | Eigene Fragen. Sie legen `Label`, einen Schlüssel (`Key`, wird sonst automatisch erzeugt), den Bereich in der App (`Shown in`, z. B. Persönliche Angaben oder Skills) und die Antwortart fest (Text, Zahl, Datum, Auswahl, Mehrfachauswahl, Ja/Nein). Optional: `Required` (Pflichtfeld), ein **Ablaufdatum** und `Visible to the worker` (abwählen für interne Fragen, die nur das Büro sieht und ausfüllt). |
| `Personal documents` | Eigene persönliche Dokumenttypen |
| `Certificates` | Eigene Zertifikatstypen |
| `Work documents` | Eigene arbeitsbezogene Dokumenttypen |

Fest eingebaute Dokumenttypen werden nur zur Ansicht aufgelistet; ungenutzte können Sie ausblenden. Eigene Einträge lassen sich deaktivieren (`Disable`), ändern (`Modify`) und löschen (`Delete`). Beim Löschen erscheint eine Warnung, weil auch alle bereits gegebenen Antworten verschwinden.

![Worker settings: eigene Fragen und Dokumenttypen](images/worker-settings.png)

### Dashboard: ablaufende Dokumente

Das `Dashboard` zeigt unter **Documents that need attention** alles, was **in den nächsten 30 Tagen abläuft oder bereits abgelaufen ist**, nach Datum sortiert:

- Arbeitserlaubnis
- Zertifikate
- Qualifikationen mit Gültigkeitsdatum
- eigene Felder mit Ablaufdatum

Mit den Filterchips oben grenzen Sie nach Art ein.

---

## 5. Admin-Panel: Events und Schichten

### Event anlegen

`Event list` → Formular zum Anlegen. Im Wesentlichen geben Sie an:

- **Titel** des Events
- **Tage** (ein oder mehrere, auch mit Lücken)
- **Gruppen/Rollen** pro Tag: Personenzahl, Stunden- oder Festbetrag, Anforderungen (Qualifikationen), Start- und Endzeit
- **Ort**: vor Ort (mit Adresse und Karte) oder online (Link bzw. Anweisungen)
- **Treffpunkt und Treffzeit** (`Meet at`): Wenn die Mitarbeitenden früher als zum Schichtbeginn da sein sollen
- **Kontaktpersonen** (intern und beim Kunden)
- **Beschreibung** und Hinweise
- **Dokumente** (siehe unten)

> **Achtung beim Enddatum:** Liegt das Ende mehr als einen Tag nach dem Beginn, zeigt die Oberfläche eine Warnung. Meist ist dann nur der Monat falsch eingetippt.

### Sichtbarkeit (Veröffentlichung)

Die Liste `Event list` zeigt je Event den Titel, den Zeitraum (`When`), die Anzahl der Tage, die Besetzung (`People`, z. B. „1 of 7 filled“, dazu „1 applied“ für Bewerbungen) und die Sichtbarkeit (`Who can see it`). Rechts stehen `Open` (Event öffnen) und `Duplicate` (Event kopieren); oben rechts legt `+ New event` ein neues Event an.

Jedes Event hat eine von drei Sichtbarkeiten. Sie ändern sie direkt in der Liste über das Auswahlfeld:

| Wert in der Liste | Bedeutung | Darstellung |
|---|---|---|
| `Draft — nobody sees it` | Noch nicht veröffentlicht – Mitarbeitende sehen es nicht | Zeile **gelb gestreift** |
| `Public — workers apply` | Passende Mitarbeitende sehen das Event und können Interesse bekunden | normal (grün) |
| `Admin assign — only assigned` | Nur das Büro weist zu; Mitarbeitende können sich nicht selbst melden | orange |

![Event list: Sichtbarkeit, Besetzung und Aktionen](images/events-list.png)

Abgesagte Events sind zusätzlich als abgesagt markiert.

### Dokumente zu einem Event

Zu einem Event können **beliebig viele Dokumente** hinterlegt werden (z. B. Einsatzplan, Dienstanweisung, Lageplan).

1. Im Formular auf **`+ Add document`** klicken.
2. Dem Dokument einen **Namen** geben.
3. Die Datei auswählen.

Mitarbeitende sehen nur die Dokumente von Events, bei denen sie **bestätigt** sind. Bestehende Dokumente lassen sich später umbenennen oder löschen.

### Event kopieren

Für wiederkehrende Aufträge das Event **duplizieren** und nur Tage und Details anpassen.

### Mitarbeitende zuweisen

Auf der Detailseite eines Events sehen Sie je Schicht:

- wer **Interesse bekundet** hat – mit `Assign` wird daraus eine Zuweisung,
- wer **zugewiesen** oder **bestätigt** ist – mit `Remove` nehmen Sie die Zuweisung zurück.

Beim Zuweisen prüft das System Regeln, u. a. aktive Person, gültige Arbeitserlaubnis und laufender Vertrag. Fehlende Qualifikationen werden als Hinweis angezeigt.

Nach der Zuweisung muss die Person **bestätigen**. Erst bestätigte Zuweisungen zählen als fest eingeplant.

### Event settings

`Event settings` ist der Ort für alles, was Sie **einmal festlegen und in jedem Event wiederverwenden**. Es gibt vier Bereiche:

- **Skills** – Fähigkeiten, die Sie von Mitarbeitenden verlangen können. Ein Skill kann **Unterbereiche (Branches)** haben, z. B. „Mathematic → Algebra, Geometry“. Ein Event kann dann den ganzen Skill oder nur einen Unterbereich verlangen. Mitarbeitende haken ihre Unterbereiche im Profil unter `Skills` an. Ob ein Skill ein Ablaufdatum hat, eine Bestätigung durch das Büro braucht oder intern bleibt, stellen Sie unter `Worker settings` → `Skills` ein.
- **Roles** – die Rollen, in die Sie Mitarbeitende einteilen (z. B. „Koch“, „Waiter“). Beim Anlegen eines Events wählen Sie pro Rolle, wie viele Personen Sie brauchen und von wann bis wann – **jede Rolle hat ihre eigenen Zeiten**. Neben jeder Rolle steht, in wie vielen Schichten sie bereits benutzt wird.
- **Location** – welche Arten von Ort Ihre Events haben dürfen. Es gibt drei: **Adresse** (die Mitarbeitenden kommen selbst dorthin), **Adresse + Treffpunkt** (alle treffen sich zuerst an einem Ort und gehen dann gemeinsam zur Adresse) und **Online – ein Link** (der Link ist nur für bestätigte Mitarbeitende sichtbar, nicht für Bewerber). Im Event-Formular können nur die hier eingeschalteten Arten gewählt werden; ist nur eine eingeschaltet, entfällt die Auswahl.
- **Team chats** – Einstellungen zu den automatischen Team-Chats pro Event.

![Event settings: Skills mit Unterbereichen](images/event-settings-skills.png)

![Event settings: Rollen](images/event-settings-roles.png)

### Chat

`Chat` ermöglicht Einzel-, Gruppen- und Rundnachrichten. Links steht die Liste der Unterhaltungen, rechts der Verlauf. Zu jedem Event kann automatisch ein **Team-Chat** entstehen (z. B. „Hotel Luxury · Team 1 · 30 Dec“). Mit `+ New broadcast` schicken Sie eine Rundnachricht an mehrere Personen. Ältere Ankündigungen sind ausgeblendet; über `Show announcements older than 30 days` blenden Sie sie ein.

![Chat: Unterhaltungen und Team-Chat](images/chat.png)

### Automatische Erinnerungen

Mitarbeitende werden vor dem Einsatz erinnert – per E-Mail und in der App. Maßgeblich ist die **Treffzeit** (`Meet at`), und wenn keine angegeben ist, der Schichtbeginn. Pro Einsatz wird nur **eine** E-Mail verschickt.

Voraussetzung: Der Zeitplaner läuft (siehe Kapitel 2). Wird jemand erst nach dem Erinnerungszeitpunkt zugewiesen, bekommt er diese Erinnerung nicht mehr.

---

## 6. Admin-Panel: Abrechnung (Accounting)

Der Menüpunkt `Accounting` hat vier Reiter. Jede Liste lässt sich mit **Group by** nach **Worker** (Mitarbeitende) oder **Event** gruppieren. Die Auswahl wird gemerkt.

### 6.1 `Waiting for approval` – Stunden prüfen und freigeben

Hier stehen die Stunden, die Mitarbeitende eingereicht haben: Start, Ende, Pause und – falls vorhanden – das unterschriebene Dokument (`Open confirmation`).

1. Prüfen Sie die Zeiten. Darüber steht, was die Person selbst eingetragen hat.
2. Korrigieren Sie bei Bedarf `Start`, `End` oder `Break`. Unter dem Feld sehen Sie sofort die Nettostunden.
3. Schreiben Sie optional eine **Notiz an die Mitarbeitenden**.
4. Klicken Sie auf **`Approve as handed in`** (unverändert) bzw. **`Approve with changes`** (wenn Sie etwas geändert haben).

Mit der Freigabe passiert Folgendes:

- Die Schicht gilt als **geleistet** und der Lohn wird berechnet.
- Falls der Schicht ein **Kunde** mit Abrechnungssatz zugeordnet ist, entsteht automatisch eine **offene Kundenabrechnung** (`pending`).
- Die Mitarbeitenden sehen die freigegebenen Stunden in ihrer App. Wurden sie geändert, sehen sie auch den Hinweis „Die Firma hat Ihre Stunden korrigiert“ samt Ihrer Notiz.

Ein Dokument ist **nicht zwingend**: Stunden können auch ohne unterschriebene Bestätigung freigegeben werden.

### 6.2 `Not handed in` – Stunden selbst eintragen

Hier erscheinen **begonnene Schichten, zu denen nichts eingereicht wurde**. Die Zeiten sind mit den **geplanten** Zeiten vorbelegt. Passen Sie sie an, wenn die Person anders gearbeitet hat, und klicken Sie auf **`Enter & approve`**. Eintragen und Freigeben erfolgen in einem Schritt. Als Notiz erscheint automatisch „Hours entered by the company.“, sofern Sie keine eigene schreiben.

### 6.3 `Approved` – Freigegebenes ansehen und korrigieren

Alle freigegebenen Stunden. Über **`Correct hours`** lassen sich Start, Ende, Pause und Notiz auch **nachträglich** ändern. Dabei gilt:

- Lohn und Gesamtsumme werden neu berechnet. Der **Stundensatz bleibt der von der Freigabe**, auch wenn der Satz der Schicht später geändert wurde.
- Ein **fester** Betrag bleibt unverändert; nur der Stundenanteil folgt den neuen Stunden.
- Die **offene Kundenabrechnung** wird mit angepasst.
- Ist die Kundenabrechnung bereits **bezahlt**, wird die Korrektur abgelehnt.

### 6.4 `Monthly costs` – die kleine Buchhaltung

Eine Übersicht der **freigegebenen Schichten, Monat für Monat**.

- Mit `‹` `›` oder dem Monatsmenü wechseln Sie den Monat.
- Die Kacheln zeigen: **Hours** (Stunden), **Hourly cost** (Stundenkosten), **Fixed cost** (Fixkosten), **Transport**, **Other costs** (sonstige Kosten) und **Total** (Summe).
- Die Tabelle darunter zeigt je Schicht Tag, Person bzw. Event, Rolle, Stunden und alle Kostenarten.

![Monthly costs: Kacheln, Gruppierung und Tabelle](images/accounting-monthly-costs.png)

**Beträge eintragen:**

- Klicken Sie direkt in der Zeile auf die Zelle `Hourly`, `Fixed` oder `Transport`, geben Sie die Zahl ein und bestätigen Sie mit **Enter**. `Esc` bricht ab. Leere Zellen zeigen `+ hourly`, `+ fixed` bzw. `+ transport`.
  - `Hourly` = Euro **pro Stunde** (Ergebnis: Stunden × Satz)
  - `Fixed` = fester Betrag
  - `Transport` = Fahrtkosten
- Die Schaltfläche **`✎ pay`** öffnet alle drei Felder auf einmal.
- **`+ cost`** fügt eine **sonstige Kosten**position hinzu (Bezeichnung und Betrag, z. B. „Bonus 20“). Mit `×` löschen Sie sie wieder.
- Stundenkosten und Fixkosten dürfen kombiniert werden (z. B. 15 €/h plus 50 € pauschal).
- Steht in einer Zeile **`no pay set`**, wurde dafür noch kein Betrag hinterlegt.

**Lohn für eine ganze Rolle auf einmal (`Set pay by role`):**

Bei großen Events mit vielen Personen pro Rolle müssen Sie nicht jede Zeile einzeln ausfüllen.

1. `Set pay by role` aufklappen. Es gibt eine Zeile pro Kombination aus Event und Rolle, mit Personenzahl und Anzahl „ohne Lohn“.
2. `€ per hour`, `Fixed €` und/oder `Transport €` ausfüllen. Felder, die Sie leer lassen, bleiben unverändert.
3. **`Apply to N`** klicken – der Betrag gilt dann für alle N Personen.

Standardmäßig werden nur Personen **ohne bisherigen Lohn** berücksichtigt, damit von Hand gesetzte Beträge nicht überschrieben werden. Wollen Sie alle ändern, haken Sie **`Also overwrite people who already have pay`** an.

> **Tipp:** Tragen Sie den Stundensatz einer Rolle am besten gleich **beim Anlegen des Events** ein. Dann wird der Lohn bei der Freigabe automatisch richtig berechnet. Gibt es für eine Rolle einen eigenen Satz, hat er Vorrang vor dem Satz der Schicht.

**Excel-Export:** Mit **`⬇ Excel`** laden Sie den angezeigten Monat als `.xlsx`-Datei herunter (z. B. `accounting-2026-12-by-worker.xlsx`). Die Datei folgt der gewählten Gruppierung (Worker oder Event), enthält nach jeder Gruppe eine **Zwischensumme** und am Ende die **Monatssumme**.

---

## 7. Die App für Mitarbeitende

Das Worker-Portal ist für das Smartphone gedacht und hat unten eine Leiste mit sechs Bereichen: `Home`, `Jobs`, `Calendar`, `Hours`, `Chat` und `Profile`.

### Registrierung und Anmeldung

- Über den **Einladungslink** aus der E-Mail legen Sie Name, Telefonnummer und Passwort fest.
- Danach melden Sie sich mit **Firmencode**, E-Mail und Passwort an.

### `Home`

Die Startseite begrüßt Sie mit Ihrem Namen und dem heutigen Datum und zeigt:

- **Next shift** – Ihren nächsten Einsatz mit Wochentag, Titel, Uhrzeit und Adresse. Bei Einsätzen mit Treffpunkt steht die **Treffzeit** direkt dabei.
- **Coming up** – die weiteren anstehenden Einsätze.
- Einen Hinweis, wenn Sie Interesse an Schichten gezeigt haben und auf eine Antwort warten (mit Link `View in Jobs`).

![Home: nächster Einsatz und kommende Einsätze](images/app-home.png)

### `Jobs`

Hier finden Sie Jobs, für die Sie sich bewerben können. Oben stehen Ihr Name und der Firmencode. Mit dem Suchfeld (`Search jobs...`) suchen Sie nach Titeln. Über das **Filter-Symbol** rechts wählen Sie, was angezeigt wird:

| Filter | Bedeutung |
|---|---|
| `All jobs` | alles |
| `Express interest jobs` | ab heute, offen für Bewerbungen (Standardansicht) |
| `My jobs` | Jobs, die Sie schon gearbeitet haben |
| `Confirmed jobs` | bestätigt – Sie müssen sie noch leisten |
| `Unconfirmed jobs` | Sie haben sich beworben, aber noch keine Bestätigung |

Öffnen Sie einen Job für Details und melden Sie Interesse an. Die Disposition entscheidet danach über die Zuweisung.

![Jobs: Suche und Filter](images/app-jobs.png)

### `Calendar`

Der Kalender hat zwei Reiter.

**`My shifts`** zeigt Ihre Einsätze im Monatskalender. Oben filtern Sie mit `All`, `Confirmed` (bestätigt), `Pending` (offen/zur Bestätigung) oder `Open` (freie Schichten). Mit `‹` `›` wechseln Sie den Monat. Die Markierungen bedeuten:

- **grün gefüllt** – Ihre bestätigte Schicht
- **orange gefüllt** – Sie warten auf jemanden (Bestätigung oder Antwort)
- **Ring** – offene Schichten, die Sie übernehmen könnten

Tippen Sie auf einen Tag, erscheinen darunter unter `Your shifts` die Einsätze dieses Tages.

![Calendar: My shifts](images/app-calendar-shifts.png)

**`My availability`** ist Ihre Verfügbarkeit. Das Büro sieht sie bei der Planung, und sie entscheidet mit darüber, ob Sie für einen Zeitpunkt vorgeschlagen werden.

1. Wählen Sie mit `‹` `›` eine **Woche**.
2. Tippen Sie auf die Zeiten, an denen Sie arbeiten können. Mit **`1 h`**, **`30 min`** oder **`15 min`** stellen Sie die Feinheit ein (z. B. wenn Sie um Viertel nach beginnen).
3. Ein Tipp auf einen **Tag** oder eine **Uhrzeit** schaltet die ganze Spalte bzw. Zeile auf einmal um.
4. Mit `Save` speichern Sie. Sie werden gefragt, ob die Verfügbarkeit **für weitere Wochen** wiederholt werden soll.

Zeiten, in denen Sie bereits eingeteilt sind, erscheinen **grün schraffiert**.

![Calendar: My availability](images/app-calendar-availability.png)

### `Hours`

Ihre vom Büro freigegebenen Arbeitsstunden (siehe [unten](#freigegebene-stunden-ansehen)).

![Hours: freigegebene Arbeitsstunden](images/app-hours.png)

### `Chat`

Hier stehen Ihre Unterhaltungen: Nachrichten vom Büro (z. B. „Admin User“) und die **Team-Chats** Ihrer Events. Zu jedem Event gibt es einen Team-Chat („Hotel Luxury Team“) und, je nach Einteilung, einen Chat pro Tag und Gruppe (z. B. „Das Weitzer Service · Team 1 · 11 Dec“). Neue Chats ohne Nachrichten zeigen `No messages yet`.

![Chat: Team-Chats und Nachrichten](images/app-chat.png)

### `Profile`

Oben steht Ihr Ausweis mit Name und Firmencode; rechts daneben `Sign out` (abmelden). Darunter folgen Bereiche, die Sie mit `+` aufklappen:

- **`My info`** – persönliche Angaben, Adresse, Bankverbindung, persönliche Dokumente, Zertifikate und Ihr Vertrag:
  - *Persönliche Angaben*: Name, Telefon, Geburtsdatum, Staatsangehörigkeit, Sprachen, Sozialversicherungsnummer u. a. Pflichtfelder sind markiert.
  - *Adresse* und *Bankverbindung*
  - *Persönliche Dokumente*: eine Liste mit einem Upload-Platz je Dokumenttyp (z. B. Foto, Pass, Versicherungskarte, Arbeitserlaubnis)
  - *Verträge*: Ihre Vertragshistorie; Verträge im Status „zur Unterschrift“ können Sie dort unterschreiben
- **`Skills`** – Fragen zu Ihren Qualifikationen (z. B. Auto, Führerschein, Erfahrung, Sprachen und alles, was Ihre Firma zusätzlich abfragt)
- **`Work documents`** – Arbeitsbestätigungen (unterschriebene Stunden) und Einsatzvereinbarungen
- **`Accounting`** (Stunden dieses Monats je Schicht bzw. Event), **`Payroll`** (Lohnberechnung zu den Stunden) und **`Share app`** (Ihr Empfehlungscode) – diese Bereiche sind noch im Aufbau.
- **`Settings`** – persönliche App-Einstellungen; derzeit noch ohne Inhalt. Allgemeine Einstellungen zum Aussehen (Farbe, Hintergrund, Schriftart) gibt es bisher nicht.

![Profile: Ausweis und Bereiche](images/app-profile.png)

Läuft ein Dokument oder eine Qualifikation bald ab, sollten Sie es rechtzeitig erneuern – das Büro sieht solche Fälle im Dashboard.

### Einen Einsatz bestätigen oder absagen

Wurden Sie einer Schicht zugewiesen, erscheint sie mit der Aufforderung zur Bestätigung.

- **`Confirm`** – Sie nehmen den Einsatz an.
- **`I can't come`** – Sie können nicht kommen. Es öffnet sich ein kleines Formular, in dem Sie einen Grund aus einer Liste wählen oder selbst schreiben; die Anfrage geht ans Büro. Das ist nur möglich, **bevor der Einsatz begonnen hat**.
- **`Withdraw interest`** – Sie ziehen ein bekundetes Interesse zurück.

Wird eine bereits bestätigte Schicht vom Büro geändert (Zeit, Ort, ...), erscheint auf der Einsatzseite der Hinweis **„This shift was updated since you confirmed“** mit einer Erklärung.

### Die Einsatzseite

Tippen Sie auf einen Einsatz, öffnet sich die Seite mit allen Informationen:

- **Zeit** (Wochentag, Datum, Start und Ende)
- **Details** zum Job und die **Adresse** (mit `Open in Maps` und Karte bei Einsätzen vor Ort)
- **Kontakt**: intern und beim Kunden, per Tipp anrufbar
- **Team**: wer sonst noch eingeteilt ist
- **Treffpunkt** mit Adresse, Zeit und Karte
- Bei Online-Einsätzen: **Link bzw. Anweisungen**
- **Dokumente**: alle zum Event hinterlegten Dateien, jede mit eigener Karte
- **Zeiterfassung** (siehe unten)

### Arbeitszeit eintragen

Sobald die Schicht begonnen hat und Sie bestätigt sind, erscheint auf der Einsatzseite der Bereich für Ihre Stunden:

1. **Start**, **Ende** und **Pause (Minuten)** eintragen.
2. Optional eine **unterschriebene Bestätigung** (z. B. vom Kunden) als Datei oder Foto anhängen. Das ist **nicht verpflichtend**.
3. Speichern. Die Stunden gehen nun zur Prüfung ans Büro.

Solange das Büro noch nicht freigegeben hat, können Sie Ihre Eingaben **jederzeit ändern** und eine andere Datei hochladen. Nach der Freigabe sind sie gesperrt.

### Freigegebene Stunden ansehen

Unter **`Hours`** sehen Sie, was das Büro freigegeben hat – pro Tag, mit Monatssummen. Die Ansicht öffnet sich auf dem **ganzen Jahr**, nach Monaten gegliedert. Mit der Schaltfläche `Month` wechseln Sie auf einen einzelnen Monat; `All data` zeigt wieder das ganze Jahr.

Haben Sie die Stunden geändert bekommen, steht dabei **„Die Firma hat Ihre Stunden korrigiert“** und gegebenenfalls eine Notiz des Büros.

---

## 8. Typischer Ablauf von A bis Z

| # | Wer | Was |
|---|---|---|
| 1 | Büro | Event mit Tagen, Gruppen, Sätzen, Treffpunkt und Dokumenten anlegen (zunächst `Draft`) |
| 2 | Büro | Auf `Public` oder `Admin assign` stellen |
| 3 | Mitarbeitende | Bei `Public` Interesse bekunden |
| 4 | Büro | Mitarbeitende zuweisen (`Assign`) |
| 5 | Mitarbeitende | Einsatz **bestätigen** |
| 6 | System | Erinnerungen vor dem Einsatz (E-Mail und App) |
| 7 | Mitarbeitende | Einsatz leisten; danach **Start, Ende, Pause** eintragen (Datei optional) |
| 8 | Büro | `Accounting` → `Waiting for approval`: prüfen, ggf. korrigieren, **freigeben** |
| 9 | Büro | Hat jemand nichts eingetragen: `Not handed in` → `Enter & approve` |
| 10 | Büro | `Monthly costs`: Beträge ergänzen (pro Rolle oder pro Person), **Excel** exportieren |
| 11 | Mitarbeitende | Freigegebene Stunden unter **Hours** einsehen |

---

## 9. Häufige Fragen und Probleme

**Ich sehe eine Änderung in der Oberfläche nicht.**
Seite mit `Strg` + `Shift` + `R` hart neu laden, damit der Browser-Cache geleert wird.

**Ein Event ist für Mitarbeitende nicht sichtbar.**
Prüfen Sie die Sichtbarkeit. `Draft` ist unsichtbar, und bei `Admin assign` können sich Mitarbeitende nicht selbst melden.

**Mitarbeitende sehen die Dokumente eines Events nicht.**
Dokumente sind nur für Personen sichtbar, die für das Event **bestätigt** sind.

**Es kommen keine Erinnerungen oder E-Mails.**
Der Zeitplaner (`schedule:work` bzw. Cronjob) und die Warteschlange (`queue:work`) müssen laufen. Im lokalen Test mit `MAIL_MAILER=log` stehen E-Mails im Log, nicht im Postfach. Wer erst nach dem Erinnerungszeitpunkt zugewiesen wurde, wird nicht mehr erinnert.

**Eine freigegebene Schicht fehlt unter „Hours“.**
Die Ansicht öffnet auf dem **ganzen Jahr**. Mit `‹` und `›` blättern Sie zu anderen Jahren; mit der Schaltfläche `Month` sehen Sie einen einzelnen Monat. Eine Schicht aus einem anderen Jahr oder Monat erscheint nur dort.

**In „Monthly costs“ steht 0,00 €, obwohl Stunden da sind.**
Für die Schicht oder Rolle war beim Anlegen kein Satz hinterlegt. Tragen Sie ihn in der Zeile ein (Zelle anklicken) oder setzen Sie ihn für eine ganze Rolle mit `Set pay by role`.

**Ich möchte freigegebene Stunden ändern, aber es geht nicht.**
Ist die zugehörige Kundenabrechnung schon als **bezahlt** markiert, sind Änderungen gesperrt. Andernfalls nutzen Sie `Approved` → `Correct hours`.

**Warum steht beim Event-Ende eine Warnung?**
Das Enddatum liegt mehr als einen Tag nach dem Start. Meist wurde der falsche Monat getippt.

**Wo ändere ich Rollen und Rechte der Büro-Benutzer?**
`Users` (Rollen vergeben) und `User settings` (Rollen und Berechtigungen definieren).

---

## Datenschutz und Sicherheit

- Jede Firma arbeitet in einer **eigenen Datenbank**; Daten anderer Firmen sind nicht sichtbar.
- Teilen Sie Ihr Passwort nicht. Zugänge für das Büro sollten nur an Personen gehen, die sie wirklich benötigen (siehe Rollen).
- Personenbezogene Daten (Bankdaten, Sozialversicherungsnummer, Ausweise) unterliegen der DSGVO. Legen Sie Aufbewahrungs- und Löschfristen für Ihr Unternehmen fest.

---

*Stand: Dezember 2026. Die Software wird laufend weiterentwickelt; Bezeichnungen und Abläufe können sich ändern.*
