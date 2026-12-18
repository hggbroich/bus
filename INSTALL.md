# Installationsanleitung (kurz)

```bash
$ git clone https://github.com/hggbroich/bus.git
$ cd bus
$ composer install --no-dev --classmap-authoritative
$ cp .env .env.local
```

Nun die Konfigurationsdatei entsprechend anpassen (siehe bspw. https://docs.schulit.de/sbl/admin/install/configuration).

```bash
$ php bin/console app:create-certificate --type saml
```

Nun im Single Sign-On unter Verwaltung -> IdP-Details den XML-Teil nach `saml/idp.xml` kopieren und abspeichern.

Im Single Sign-On nun einen neuen SchulIT-Dienst hinzufügen und die Autoconfig-URL `https://busticket.example.com/autoconfig`
verwenden.

```bash
$ php bin/console assets:install
$ php bin/console importmap:install
$ php bin/console asset-map:compile
$ php bin/console cache:clear
$ php bin/console doctrine:migrations:migrate --no-interaction
```

Nun im SSO den entsprechenden Benutzern die Rechte zuweisen.

## Protokoll

Das Protokoll zeichnet Änderungen an Bestellungen, Schülern und Stammdaten auf. Administratoren sehen es unter
„Protokoll“. Zwei Einstellungen in der `.env.local` steuern es:

- `AUDIT_ENABLED` schaltet das Protokoll ein (`true`) oder aus (`false`).
- `AUDIT_RETENTION_DAYS` legt fest, nach wie vielen Tagen Einträge gelöscht werden. Bei `0` bleiben alle Einträge
  erhalten. Das Protokoll enthält personenbezogene Daten, daher für den Betrieb eine Dauer festlegen, die zu den
  Löschfristen der Schule passt.

Das Löschen läuft täglich mit den übrigen geplanten Aufgaben. Von Hand geht es mit:

```bash
$ php bin/console app:audit:cleanup
```


## Tests

Die Tests benötigen eine eigene Datenbank. An den Namen aus `DATABASE_URL` wird automatisch `_test` angehängt. Die Zugangsdaten
gehören in die Datei `.env.test.local`, da `.env.local` bei Tests nicht berücksichtigt wird.

Die Schlüssel für die Tests der SAML-Anmeldung werden bei jedem Testlauf in `tests/Fixtures/saml` neu erzeugt.

**Wichtig:** Vor jedem Test werden alle Daten in der Testdatenbank gelöscht.

```bash
$ php bin/console doctrine:database:create --env=test --if-not-exists
$ php bin/console doctrine:migrations:migrate --env=test --no-interaction
$ php vendor/bin/phpunit
```
