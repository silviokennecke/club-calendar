---
title: Ressourcen
order: 25
description: Orte als Ressource festlegen, die nur einmal zur gleichen Zeit genutzt werden können.
---

# Ressourcen

:::note
Ressourcen anlegen, ändern und löschen darfst du mit der Berechtigung **Ressourcen verwalten** (standardmäßig nur Admins). Wer sie sehen darf, legen die Berechtigungen fest.
:::

Eine Ressource ist ein Ort, den dein Verein nur einmal zur gleichen Zeit nutzen kann, z. B. eine Halle oder ein Raum. Jede Ressource gehört zu einem [Ort](help:organize/locations) und gilt für den ganzen Verein.

## Wo finde ich sie?

Seitenleiste, unter **Ressourcen** der Eintrag **Verwaltung**. Du kannst auch unter **Verein** **Orte und Gruppen** und dann den Tab **Ressourcen** öffnen.

![Liste der Ressourcen](shot:resources-list)

## Ressource anlegen

1. Wähle **Ressource anlegen**.
2. Wähle den **Ort**. Es stehen nur Orte zur Auswahl, die noch keine Ressource sind.
3. Prüfe den **Namen**. Er ist zuerst der Name des Ortes.
4. Stelle ein, ob **Doppelbelegung erlauben** gelten soll und wie viele Stunden **Pufferzeit** zwischen zwei Terminen liegen sollen (0 bis 24).
5. Wähle **Speichern**.

![Dialog zum Anlegen einer Ressource](shot:resources-form)

Auch bei erlaubter Doppelbelegung werden Überschneidungen weiterhin als Warnung angezeigt.

## Favoriten

Wähle den Stern bei einer Ressource, um sie zum Favoriten zu machen. Favoriten sind persönlich: Nur du siehst sie. Sie erscheinen in der Seitenleiste unter **Ressourcen**, unterhalb von **Verwaltung**, und öffnen direkt den Kalender der Ressource. Wähle den Stern erneut, um einen Favoriten zu entfernen.

## Kalender der Ressource

Bei jeder Ressource führt die Schaltfläche **Kalender** zu einer Monats- und Wochenansicht. Sie zeigt alle Termine, die an diesem Ort stattfinden, aus allen Kalendern des Vereins, auch aus archivierten.

![Kalender einer Ressource](shot:resources-calendar)

Mit **Ressource wechseln** über dem Kalender suchst du eine andere Ressource und öffnest direkt ihren Kalender; Monats- oder Wochenansicht und Datum bleiben erhalten.

- Mit dem Recht für Details siehst du veröffentlichte Termine mit Name und Kalender, Entwürfe nur bei Kalendern, deren Entwürfe du sehen darfst.
- Wer den Kalender einer Ressource sehen darf, aber nicht deren Details, sieht nur, wann sie **Belegt** ist, mit Kalender und Uhrzeit. Welche Ressourcen jemand sieht, legst du in den Berechtigungen fest.
- Der Kalender dient zum Nachschauen. Wenn du Termine anlegen darfst, legst du hier mit **Termin anlegen** oder über einen Tag im Monat einen Termin an: Du wählst den Kalender (gibt es nur einen passenden, entfällt die Frage), danach öffnet sich das Terminformular mit dem Ort der Ressource schon eingetragen.

![Frage, für welchen Kalender der Termin angelegt wird](shot:resources-create-event-dialog)

## Wenn eine Ressource belegt ist

Beim Anlegen oder Ändern eines Termins zeigt das Formular unter dem Ort, ob die Ressource schon belegt ist:

- **Gelb (Warnung)**: Überschneidung mit einem Entwurf, Verletzung der Pufferzeit, oder Überschneidung mit einem veröffentlichten Termin bei erlaubter Doppelbelegung. Du kannst speichern und veröffentlichen.
- **Rot (Fehler)**: Überschneidung mit einem veröffentlichten Termin, obwohl Doppelbelegung nicht erlaubt ist. Der Termin lässt sich dann nicht veröffentlichen, auch nicht über die Sammelaktion, eine Terminreihe, eine Vorlage oder den Import. In diesen Fällen zeigt die App dieselbe Liste und es wird nichts gespeichert.

Wer die Berechtigung **Doppelbuchung bestätigen** hat (standardmäßig nur Admins) und Termine veröffentlichen darf, bekommt bei einer untersagten Doppelbuchung eine Bestätigungsabfrage mit den betroffenen Terminen. Bestätigst du, wird der Termin trotzdem gespeichert und veröffentlicht. Das wird im Protokoll des Vereins festgehalten. Ohne diese Berechtigung bleibt es bei der Ablehnung.

![Abfrage „Trotzdem doppelt buchen?“ mit den betroffenen Terminen](shot:double-booking-confirm)

Als **Entwurf** lässt sich ein Termin immer speichern. Deine Eingaben bleiben erhalten, wenn das Speichern abgelehnt wird.

## Wer eine Ressource sehen darf

Ob jemand den Kalender einer Ressource sehen darf, legt die Berechtigung **Ressourcen-Kalender ansehen** fest, die Belegung im Detail die Berechtigung **Belegung im Detail sehen**. Für normale Mitglieder sind beide standardmäßig aus. Du kannst sie für eine einzelne Ressource ergänzen: Wähle bei der Ressource „bearbeiten“ und öffne den Bereich **Berechtigungen**. Mehr dazu unter [Rollen und Berechtigungen](help:settings/roles).

![Bereich „Berechtigungen“ im Dialog „Ressource bearbeiten“](shot:resource-permissions)

## Bearbeiten und löschen

Wähle bei einer Ressource „bearbeiten“, um Name und Einstellungen zu ändern. Der Ort selbst lässt sich nicht ändern. Beim Löschen bleibt der Ort erhalten, er ist danach nur keine Ressource mehr.

## Siehe auch

- [Orte](help:organize/locations)
