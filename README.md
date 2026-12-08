# Stackwart

**Updates für Windows-Nutzer mit Docker Desktop und lokaler KI, ohne Linux-Kenntnisse.**

Stackwart ist eine Übersichtsseite im Browser. Sie zeigt dir, für welche deiner Docker-Dienste
(zum Beispiel n8n, Ollama, Open WebUI), KI-Modelle und für Docker Desktop selbst es Updates gibt,
und spielt sie auf Knopfdruck ein: vorher wird gesichert, bei einem Fehler geht es zurück.

> Stackwart ist noch jung (Beta). Probiere es zuerst dort aus, wo ein Fehler nicht weh tut, und
> halte von wichtigen Daten eine eigene Sicherung.

![Startseite mit Übersicht und Update-Plan](docs/bilder/startseite.jpg)

*Alle Bilder zeigen Beispieldaten.*

## Was es kann

- **Sehen, was veraltet ist.** Container, Ollama-Modelle und Docker Desktop auf einer Seite.
- **Sicher aktualisieren.** Haken setzen, „Updates durchführen“, sofort oder zu einer ruhigen Zeit.
  Vor jedem Dienst wird gesichert. Startet die neue Version nicht, kommt die alte samt Daten zurück.
- **Nichts ungefragt.** Voreinstellung ist „Nur beobachten“. Große Versionssprünge werden nur
  gemeldet.
- **KI-Modelle im Blick.** Neue Stände werden erkannt, ohne etwas herunterzuladen. Geladen wird
  erst auf Klick.
- **Docker Compose.** Auf deinen Klick „Zugriff erlauben“ ändert Stackwart auch die Versionszeile
  in deinen Compose-Dateien.
- **Nachricht aufs Handy** (freiwillig, über ntfy).

![Einzelne Dienste, Docker-Desktop-Update und neue Hauptversionen](docs/bilder/dienste.jpg)

## Was es nicht kann

- Docker Desktop installiert es nicht selbst. Es meldet die neue Version und verlinkt den Installer
  von Docker.
- Datenbanken werden nicht „fachgerecht“ exportiert: Gesichert werden die Dateien des Speichers.
  Für wichtige Datenbanken brauchst du eine eigene Sicherung.
- Die Oberfläche gibt es nur auf Deutsch.

## Voraussetzungen

- Windows mit **Docker Desktop** (läuft und zeigt „running“)
- Internetverbindung
- Git, Linux-Kenntnisse oder das Bearbeiten von Dateien brauchst du **nicht**

## Installieren

1. Oben auf dieser GitHub-Seite auf den grünen Knopf **Code** klicken, dann **Download ZIP**.
2. Die ZIP-Datei mit Rechtsklick → **Alle extrahieren** entpacken, an einen Ort, an dem der Ordner
   bleiben kann (nicht im Download-Ordner liegen lassen, kein Netzlaufwerk).
3. Im entpackten Ordner **`start-windows.bat`** doppelklicken. Beim ersten Mal dauert es ein paar
   Minuten. Fragt Windows, ob die Datei ausgeführt werden soll, bestätige das.
4. Der Browser öffnet <http://localhost:8099>. Lege ein **Passwort** fest (mindestens 10 Zeichen).
5. Ein kurzer **Einrichtungs-Assistent** führt dich durch den Rest. Danach auf
   „Jetzt auf Updates prüfen“ klicken.

Die Datei `start-windows.bat` brauchst du zum Öffnen nicht mehr. Stackwart läuft im Hintergrund,
auch nach einem Neustart. Du öffnest es über die Verknüpfung auf dem Desktop oder unter
<http://localhost:8099>.

![Erster Schritt des Einrichtungs-Assistenten](docs/bilder/einrichtung.jpg)

## Stackwart aktualisieren

Gibt es eine neue Version, steht das oben auf der Startseite, mit dem Knopf
**„Stackwart aktualisieren“**. Ohne deinen Klick passiert nichts. Einstellungen und Backups bleiben,
danach meldest du dich neu an. Startet die neue Version nicht, wird die alte wiederhergestellt.

Von Hand geht es auch: neue ZIP herunterladen, den **Inhalt** des Ordners `stackwart-main` in deinen
bisherigen Programmordner kopieren (vorhandene Dateien ersetzen) und `start-windows.bat` ausführen.

## Bitte lesen: Sicherheit

Stackwart darf alles, was Docker darf. Es sieht **alle** Container des Rechners und kann sie
ersetzen. Wer Zugriff auf die Seite und das Passwort hat, hat praktisch Zugriff auf den Rechner.

- Die Seite ist nur auf **diesem Rechner** erreichbar. Gib sie nicht ins Internet frei.
- Verwende ein eigenes, starkes Passwort.
- „Stackwart aktualisieren“ lädt Programmcode aus diesem Repository und führt ihn aus. Klicke nur,
  wenn du dem Projekt vertraust.
- Sicherheitslücken bitte vertraulich melden: siehe [SECURITY.md](SECURITY.md).

## Wenn etwas nicht klappt

**Die Seite lässt sich nicht öffnen.** Läuft Docker Desktop? Dann `start-windows.bat` noch einmal
ausführen und die Meldung im Fenster lesen.

**„Port is already allocated“.** Der Port 8099 ist belegt. Lege im Programmordner eine Datei `.env`
mit der Zeile `UT_PORT=8100` an und starte `start-windows.bat` erneut. Die Adresse ist dann
<http://localhost:8100>.

**„tls: bad record MAC“ oder abgebrochener Download beim ersten Bauen.** Ein bekanntes Problem von
Docker Desktop. `start-windows.bat` einfach noch einmal ausführen, schon Geladenes bleibt erhalten.
Hilft das nicht: Docker Desktop neu starten oder VPN und Webfilter kurz ausschalten.

**Ollama „nicht erreichbar“.** Läuft Ollama direkt unter Windows, lautet die Adresse
`http://host.docker.internal:11434`, nicht `localhost`.

**Alles andere.** In Stackwart oben auf **Systemprüfung** klicken: Sie erklärt jeden Befund und
ändert nichts. Der **Diagnosebericht** (Einstellungen) fasst deine Umgebung ohne Passwörter und
Adressen zusammen. Verschickt wird er nur, wenn du das selbst tust.

Fragen und Rückmeldungen: ein [Issue auf GitHub](https://github.com/TMH-MEDIA/stackwart/issues)
(öffentlich lesbar, also keine Zugangsdaten hineinschreiben) oder **kontakt@tmh-media.info**.

## Wieder entfernen

In Docker Desktop unter „Containers“ die beiden Einträge `stackwart-…` löschen. Deine Einstellungen
und Backups bleiben in den Volumes `stackwart-data` und `stackwart-backups`, bis du sie dort
ausdrücklich löschst. Deine anderen Dienste sind davon nicht betroffen.

## Für Fortgeschrittene

Alle Einzelheiten (Linux/macOS, Zugriff aus dem eigenen Netz, zweite Instanz, Compose, ntfy, Format
des Diagnoseberichts, Entwicklung) stehen in der [technischen Referenz](REFERENCE.md) (englisch).

---

**In English:** Stackwart is a self-hosted update dashboard for Docker containers, Ollama models and
Docker Desktop, made for Windows users. The user interface is German only. See the
[reference](REFERENCE.md).

## Lizenz

[Apache License 2.0](LICENSE). Der Name „TMH Media“ und sein Logo sind davon ausgenommen.
