# IP-Symcon TemperaturDashboard

Eigenständiges IP-Symcon-Modul zur Anzeige von Innen- und Außentemperatur.

## Funktionen
- Aktuelle Temperaturwerte für Drinnen und Draußen
- Gemeinsames Liniendiagramm für beide Temperaturverläufe
- Historische Werte aus dem IP-Symcon Archiv-Control
- Zeitraum von 1 bis 365 Tagen
- Aktualisierungsintervall 15 bis 3600 Sekunden
- HTML-Ausgabe über die öffentliche Methode `GetDashboardHTML()`

## Einrichtung
1. Modul-Repository in IP-Symcon hinzufügen und Modul installieren.
2. Instanz anlegen.
3. Innen- und Außentemperaturvariablen sowie Archiv-Control auswählen.
4. Beide Temperaturvariablen müssen im Archiv-Control protokolliert werden.
5. Die Ausgabe von `GetDashboardHTML()` in einer HTMLBox verwenden.
