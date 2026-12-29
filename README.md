# TypoVigil

## Worum es geht

Wer mehrere TYPO3-Seiten betreut, verliert leicht den Überblick: Welche Instanz
läuft auf welcher Version? Welche Erweiterung ist veraltet? Und vor allem — bei
welchem dieser Updates geht es nicht um neue Funktionen, sondern um eine
bekannte Sicherheitslücke?

Diese Fragen einzeln pro Projekt zu beantworten, kostet jedes Mal Zeit. Genau
das nimmt TypoVigil ab: Jede überwachte Seite meldet ihren Stand an eine
zentrale Stelle, die den Bestand automatisch mit den offiziellen
Sicherheitsmeldungen von TYPO3 und Packagist abgleicht. Auf einen Blick sichtbar
wird dadurch, wo Handlungsbedarf besteht und wie dringend er ist.

## Wie es aufgebaut ist

Das System besteht aus zwei Teilen, die klar getrennt sind.

Auf jeder überwachten Seite läuft eine kleine Erweiterung, der **Agent**. Er
sammelt die installierte TYPO3-Version und alle aktiven Erweiterungen und
schickt diese Liste an die Zentrale. Mehr tut er nicht — er liest nur, greift
nirgends ein und öffnet selbst keinen Zugang von außen.

Die **Zentrale** ist eine eigene TYPO3-Installation. Sie nimmt die Meldungen
entgegen, vergleicht die gemeldeten Versionen mit den offiziellen Quellen und
stellt das Ergebnis dar.

Wichtig ist die Richtung: Die überwachten Seiten melden sich von sich aus bei
der Zentrale. Für das Monitoring greift die Zentrale nie auf sie zu — keine
überwachte Installation braucht dafür eine von außen erreichbare
Schnittstelle.

Zwei Ausnahmen gibt es, beide nur auf ausdrückliche Anforderung und nur für
Projekte, bei denen das eingerichtet wurde: Für ein Backup verbindet sich die
Zentrale zur Datenbank des Projekts, und für ein Update startet sie einen
Workflow in dessen Repository. Die laufende Installation selbst wird auch
dabei nicht angefasst.

### Warum TYPO3 als Grundlage

Die Zentrale hätte auch eine eigenständige Anwendung sein können. TYPO3 bringt
aber alles schon mit, was ein solches Werkzeug braucht: Benutzerverwaltung,
Anmeldung, Rechtevergabe, Schutz vor gängigen Angriffen und eine fertige
Oberfläche zum Pflegen von Datensätzen. Auf dieser Basis blieb nur die
eigentliche Fachlogik zu bauen — nichts von der Sicherheitsinfrastruktur musste
selbst entwickelt werden.

## Zwei Sichten, bewusst unterschiedlich

Im **Backend** sieht die Agentur die vollständige Liste: jede Erweiterung mit
installierter und verfügbarer Version, sortiert nach Dringlichkeit.

Im **Frontend** können sich Kunden anmelden und den Zustand ihrer eigenen Seite
einsehen: als Übersicht mit Ampel je Installation und in der Detailansicht mit
allen Komponenten als eingefärbte Kennzeichen samt Versionsnummer.

Dass dort die vollständige Liste steht, ist eine bewusste Entscheidung des
Betreibers und nicht selbstverständlich: Sie nennt die genaue Version jeder
Komponente, auch der verwundbaren. Wer das nicht möchte, blendet die Liste im
Kundenbereich aus und belässt es bei den Kennzahlen.

Jeder Kunde sieht ausschließlich die ihm zugeordneten Projekte. Diese Prüfung
findet im Programmcode selbst statt, nicht nur über den Seitenschutz — sonst
ließe sich durch Ändern der Adresszeile ein fremdes Projekt aufrufen.

## Frei platzierbare Content Blocks

Neben der eigentlichen Kunden- und Projektverwaltung bringt die Zentrale zwei
Content Blocks mit, die sich auf beliebigen Seiten platzieren lassen:

- **Security Sources** — Sicherheitsmeldungen für eine redaktionell gepflegte
  Liste von Composer-Paketen, mit Filter nach Schweregrad
- **CLI Commands** — alle TYPO3-Console-Commands, filterbar nach Hauptversion
  (12/13/14), mit Klick-zum-Kopieren je Befehl

Beide holen ihre Daten bei jedem Seitenaufruf live von den offiziellen Quellen
(Packagist bzw. das TYPO3-Core-Repository auf GitHub) und cachen sie für 24
Stunden, damit kein Aufruf auf eine der drei unterstützten Quellen wartet.

Die CLI-Command-Liste liest dabei drei verschiedene Registrierungsstile aus,
weil TYPO3 sie zwischen den Versionen geändert hat: das `console.command`-Tag
in `Configuration/Services.yaml` (12/13), das `#[AsCommand]`-Attribut an der
Befehlsklasse (ab 14), und den älteren `parent::__construct('name')` +
`setDescription(...)`-Stil, den einzelne Core-Befehle (z. B. `cache:flush`)
auch in 14 noch verwenden.

## Einstufung

- **kritisch** — für die installierte Version ist eine Sicherheitslücke bekannt,
  oder beim TYPO3-Kern liegt ein neueres Sicherheitsrelease vor
- **veraltet** — eine neuere Version ist verfügbar, ohne bekannte Lücke
- **aktuell** — nichts zu tun

Wenn sich eine Seite längere Zeit nicht meldet, wird das eigens angezeigt. Ein
ausgefallener Agent darf nicht wie „alles in Ordnung" aussehen.

## Datenquellen

- get.typo3.org — Kernversionen samt Kennzeichnung als Sicherheitsrelease
- Packagist — neueste Version je Paket
- Packagist Security Advisories — bekannte Sicherheitslücken
- TYPO3 Extension Repository — Rückfallebene für Erweiterungen ohne
  Composer-Paket

## Stack

- TYPO3 v14.3
- PHP 8.4
- MariaDB 11.8
- Apache
- Symfony Messenger (Doctrine-Transport, eigene Warteschlangentabelle) für den
  Backup-Worker

## Eigene Erweiterungen

- typovigil — Datenmodell, Schnittstelle, Abgleich, Backend-Modul
- typovigil_sitepackage — Frontend für den Kundenzugang
- typovigil_agent — läuft auf den überwachten Seiten

## Zentrale installieren

Benötigt wird nur Docker mit dem Compose-Plugin.

```bash
git clone https://github.com/maidem/typovigil.git
cd typovigil
./install.sh https://hub.example.org
```

Das Skript erzeugt alle Passwörter, startet Datenbank und Zentrale, holt das
Zertifikat und zeigt am Ende die Zugangsdaten. Seiten, Login, Ordner und
Agentur-Gruppe legt die Zentrale beim ersten Start selbst an. Die Domain muss
auf den Server zeigen, die Ports 80 und 443 müssen frei sein.

- **Nur ausprobieren:** `./install.sh` ohne Adresse, dann http://localhost:8080
- **Hinter einem vorhandenen Proxy:** `./install.sh https://hub.example.org --no-https`,
  der Proxy leitet dann an `127.0.0.1:8080` weiter
- **Aktualisieren:** `git pull && ./install.sh`

Die Passwörter liegen in `.env`. Diese Datei gehört ins Backup: Ohne den
Schlüssel darin sind gespeicherte Datenbank-Passwörter nicht mehr lesbar.

Impressum und Datenschutzerklärung sind als leere Seiten angelegt und müssen
noch ausgefüllt werden.

## E-Mail-Alarm

Die Zentrale schickt eine Sammelmail, sobald ein neuer kritischer Fund
auftaucht oder ein Agent sich seit 48 Stunden nicht gemeldet hat. Jeder Fund
wird einmal gemeldet. Geprüft wird stündlich mit `typovigil:check-and-analyze`.

In `.env` eintragen und `./install.sh` erneut ausführen:

```bash
ALERT_EMAIL=du@example.org
MAIL_FROM=typovigil@example.org
SMTP_SERVER=smtp.example.org:465
SMTP_USER=typovigil@example.org
SMTP_PASSWORD='...'
```

Ohne Docker Compose heißen die Variablen `TYPOVIGIL_ALERT_EMAIL`,
`TYPOVIGIL_MAIL_FROM`, `TYPO3_SMTP_SERVER`, `TYPO3_SMTP_USER` und
`TYPO3_SMTP_PASSWORD`.

## Lokale Entwicklung

- DDEV

```bash
ddev start
ddev exec vendor/bin/typo3 extension:setup
ddev exec vendor/bin/typo3 typovigil:setup   # nur bei leerer Datenbank nötig
```

Prüfroutinen:

```bash
ddev exec php packages/typovigil/Tests/SeverityResolverTest.php
ddev exec php packages/typovigil/Tests/BackupBeforeUpdateServiceTest.php
ddev exec php packages/typovigil/Tests/access-separation-check.php
ddev exec php packages/typovigil/Tests/config-check.php
ddev exec php packages/typovigil/Tests/autoload-check.php
ddev exec php packages/typovigil/Tests/AgentSetupTest.php
ddev exec php packages/typovigil/Tests/PackageCarryOverTest.php
```

Die ersten beiden decken die heiklen Stellen ab: die Einstufung der
Dringlichkeit und die Trennung der Kundenzugänge.

## Seite verbinden

1. In der Zentrale unter *Sites → TypoVigil* auf *Neues Projekt* klicken, Titel
   eintragen, speichern und schließen
2. Das Modul zeigt jetzt den fertigen Befehl für die Seite. Kopieren und dort im
   Projektverzeichnis ausführen

Der Befehl installiert den Agent, prüft die Verbindung, sendet den ersten
Bericht und legt die tägliche Planer-Aufgabe an. Fehlt auf dem Server der
Cronjob für den Planer, nennt er die passende Crontab-Zeile.

Läuft die Seite als Container, stehen direkt darunter zwei
Umgebungsvariablen für den Deploy. Mehr ist dort nicht nötig: `extension:setup`
legt die Aufgabe an und meldet geänderte Versionen sofort. Voraussetzung ist
`typovigil-agent` ab v2.2.

Der Zugangsschlüssel wird nur dieses eine Mal angezeigt, gespeichert ist nur
seine Prüfsumme. Geht er verloren, stellt *Neuen Token ausstellen* einen neuen
aus und zeigt den Befehl erneut.

Wer das Projekt im Kundenbereich sehen darf, wird im Datensatz unter *Zugriff*
festgelegt.

Für einen neuen Kunden kommt ein Frontend-Benutzer im Ordner *Kunden* hinzu, der
dort seinen Projekten zugeordnet wird. Wer alle Projekte sehen soll,
kommt stattdessen in die Agentur-Gruppe; deren Nummer trägt man einmalig in den
Einstellungen der Erweiterung ein.

Damit läuft das Monitoring. Soll das Projekt darüber hinaus auch gesichert und
aktualisiert werden können, kommen die Reiter *Datenbank* und *Repository*
hinzu — siehe nächster Abschnitt.

## Updates: Freigabe, Backup, Pull Request

Ein Update anzustoßen ist an drei Bedingungen geknüpft, die nacheinander
erfüllt sein müssen. Der Knopf *Update beauftragen* bleibt gesperrt, solange
eine davon offen ist, und nennt jeweils, welche.

**1. Die KI-Berichte sind freigegeben.** Zu jedem kritischen Fund schreibt
TypoVigil eine Risikoeinschätzung: wie dringend das Update ist, was dabei
kaputtgehen kann und wie viel getestet werden muss. Die KI bekommt dafür nur
Paketnamen, Versionen und öffentliche Meldungen, keine Kundendaten. Solange eine davon nicht gelesen und
freigegeben wurde, geht es nicht weiter — die Freigabe ist die Stelle, an der
ein Mensch die Einschätzung bestätigt.

**2. Ein Backup wurde gemacht.** Nicht geplant, nicht geprüft: gemacht, auf
Knopfdruck. TypoVigil erstellt den Datenbank-Dump selbst und stößt zusätzlich
das Backup des Storage-Volumes auf der Hosting-Plattform an, falls dort eines
verknüpft ist. Erst wenn beides erfolgreich war, zählt es.

Der Knopf löst das nicht mehr selbst aus, sondern reiht den Auftrag über
Symfony Messenger ein und kehrt sofort zurück — ein Dump kann Minuten dauern,
in denen vorher der Tab eingefroren war. Die Projektansicht zeigt währenddessen
den Fortschritt (`Backup in Warteschlange…` → `Datenbank wird gesichert…` →
ggf. `Storage-Backup wird angestoßen…`) und pollt dafür alle zwei Sekunden
`backupStatus`, bis der Lauf abgeschlossen ist.

Das Backup gilt für den Paketstand, gegen den es gemacht wurde. Meldet der
Agent danach andere Versionen, ist es verbraucht und muss erneut angestoßen
werden — ein Backup, das den zu aktualisierenden Zustand nicht enthält, nützt
beim Zurückrollen nichts.

**3. Dann erst das Update.** TypoVigil startet einen Workflow im Repository
des Projekts, der `composer update` ausführt, einen Pull Request mit der
geänderten `composer.lock` öffnet und ihn sofort selbst mergt — eine zweite
Freigabe für den Merge gibt es nicht, der Klick auf *Update beauftragen* war
sie bereits. Der Merge löst den Deploy-Workflow des Projekts aus; erst dabei
ändert sich die laufende Installation.

Vor dem Merge richtet der Workflow das aktualisierte Projekt auf einer leeren
Datenbank ein und führt `composer test` aus, falls das Projekt das anbietet.
Scheitert das, bleibt der Pull Request offen. Ist in den Repository-Variablen
`TYPOVIGIL_SITE_URL` gesetzt, ruft der Workflow nach dem Deploy die Seite auf
und wird rot, wenn sie nicht antwortet. Zurückgerollt wird nicht automatisch.

Das ist der entscheidende Unterschied zu einem Update direkt auf dem Server:
Git bleibt die maßgebliche Quelle. Eine lokale Arbeitskopie holt denselben
Stand mit `git pull`, und beim nächsten Deploy wird nichts überschrieben.

### Einrichten

Am Projekt, Reiter *Datenbank*: Host, Port, Name, Benutzer und Passwort der
überwachten Installation. Das Passwort wird verschlüsselt gespeichert
(AES-256-GCM, Schlüssel ist `TYPO3_ENCRYPTION_KEY`) und ist nötig, weil
TypoVigil den Dump selbst erstellt — die Hosting-Plattform kann
Datenbank-Backups nur planen, nicht sofort auslösen.

Reiter *Hosting-Plattform*, optional: Application-UUID und Volume-UUID, wenn
zusätzlich das Dateiverzeichnis gesichert werden soll. Die Volume-UUID stammt
aus der API (`GET /applications/{uuid}/storages`), nicht aus dem in der
Oberfläche angezeigten Namen. Ohne diese Angaben wird nur die Datenbank
gesichert — was ein `composer update` ohnehin allein betrifft.

Reiter *Repository*: `owner/repo` des Projekts. In diesem Repository muss
`.github/workflows/typovigil-update.yml` liegen (Vorlage unter
`Documentation/examples/`), und unter Settings → Actions → General muss
*Allow GitHub Actions to create and approve pull requests* aktiv sein. Die
Vorlage merged den Pull Request selbst, ohne zweite Freigabe — ändert sich
dort etwas, muss die Kopie in jedem bereits eingebundenen Projekt-Repository
manuell nachgezogen werden, TypoVigil aktualisiert sie nicht automatisch.

Auf der Zentrale als Umgebungsvariablen: `TYPOVIGIL_GITHUB_TOKEN` (Fine-grained
PAT mit *Actions: Read and write*), für das Storage-Backup zusätzlich
`TYPOVIGIL_COOLIFY_API_URL` und `TYPOVIGIL_COOLIFY_API_TOKEN`.

Alle Zugangsdaten gehören in die Umgebung, nicht in die
Extension-Konfiguration: `config/system` wird bei jedem Container-Deploy neu
aus dem Image erzeugt, dort eingetragene Werte sind danach weg.

### Wohin die Dumps gehen

Nach `var/backups`. Mit `./install.sh` (Docker Compose) ist das ein eigenes
Volume, die Dumps überstehen also jedes Update. Wer das Image anders betreibt
(z. B. Coolify), muss selbst ein Volume auf `/var/www/html/var/backups` legen,
sonst sind sie beim nächsten Deploy verloren. Der Pfad ist über
`backupDirectory` in der Extension-Konfiguration einstellbar.

### Wiederherstellen

```bash
docker compose exec -u www-data hub php vendor/bin/typo3 typovigil:restore 1            # Dumps auflisten
docker compose exec -u www-data hub php vendor/bin/typo3 typovigil:restore 1 <datei>    # einen einspielen
```

`1` ist die Nummer des Projekts. Das Einspielen überschreibt die laufende
Datenbank und fragt deshalb nach. Vorher wird der aktuelle Stand gesichert, ein
Irrtum lässt sich also auf demselben Weg zurücknehmen. Unvollständige Dateien
werden abgelehnt. Tabellen, die erst nach dem Dump entstanden sind, bleiben
stehen. Das Storage-Backup spielt man über die Hosting-Plattform zurück.

### Auf der Kommandozeile

```bash
php vendor/bin/typo3 typovigil:backup <projekt-uid>
```

Läuft synchron und direkt, ohne die Warteschlange — für den Knopf im Backend
gilt das Folgende.

Backups laufen ausschließlich auf Anforderung. Der stündliche Abgleich
(`typovigil:check-and-analyze`) prüft Versionen und schreibt KI-Berichte — er
sichert nichts.

### Der Backup-Worker

Der Knopf *Jetzt sichern* schreibt nur einen Auftrag in die Warteschlange
(eigene Tabelle `tx_typovigil_backup_queue`, ein Symfony-Messenger-Transport).
Abgearbeitet wird er von einem eigenen Hintergrundprozess:

```bash
php vendor/bin/typo3 messenger:consume backup
```

Im Container-Deploy läuft das bereits automatisch — `docker-entrypoint.sh`
startet neben Apache eine Endlosschleife, die diesen Befehl mit
`--time-limit=55` neu startet, sobald er (planmäßig, als Schutz vor
Speicherlecks in einem lange laufenden PHP-Prozess) beendet wurde. Logs stehen
in `/var/log/typovigil-backup-worker.log`.

**Wichtig für andere Umgebungen:** Ohne laufenden Worker bleibt ein
angestoßenes Backup dauerhaft auf `Backup in Warteschlange…` stehen — es
passiert einfach nichts. Wer TypoVigil nicht über dieses Docker-Image betreibt
(klassisches Hosting, eigener Server ohne den Entrypoint), muss den Worker
selbst dauerhaft am Laufen halten, z. B. als systemd-Service oder Supervisor,
der bei Absturz automatisch neu startet. Ein Scheduler-Task, der den Befehl nur
minütlich kurz anstößt, geht ebenfalls, verzögert dann aber jedes Backup um bis
zu eine Minute.

Der Status des letzten Backups steht danach in der Projektansicht, samt
Hinweis, ob er noch zum aktuellen Paketstand passt.

## Deploying

- Github Actions

## Liveserver

- Ubuntu 24.04.5 LTS
- Docker
