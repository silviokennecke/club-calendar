---
title: Rollen und Berechtigungen
order: 105
description: Eigene Rollen anlegen, Berechtigungen in der Matrix festlegen und Mitgliedern Rollen geben.
---

# Rollen und Berechtigungen

:::note
Dafür brauchst du die Berechtigung **Rollen und Rechte verwalten**. Standardmäßig haben sie nur Admins.
:::

Was jemand im Verein tun darf, legen **Berechtigungen** fest, zum Beispiel **Termine veröffentlichen** oder **Feeds verwalten**. Eine **Rolle** bündelt mehrere Berechtigungen. Welche Standard-Rollen es gibt und was sie dürfen, steht unter [Rollen im Verein](help:getting-started/roles). Auf dieser Seite legst du eigene Rollen an und vergibst Rollen.

## Eigene Rolle anlegen

1. Öffne **Verein verwalten** und wähle **Rollen**.
2. Klicke auf **Rolle anlegen**.
3. Gib einen **Namen** ein. Mit **Rechte übernehmen von** startest du mit den Berechtigungen einer vorhandenen Rolle, sonst beginnst du leer.
4. Klicke auf **Rolle anlegen**.

![Dialog „Rolle anlegen“ mit Name und Vorlage](shot:roles-create-dialog)

Die neue Rolle erscheint als Spalte in der Matrix.

![Rechte-Matrix mit den Rollen als Spalten und den Berechtigungen als Zeilen](shot:roles-matrix)

## Die Matrix bedienen

In der Matrix stehen die Rollen als Spalten und die Berechtigungen als Zeilen. Sie sind in drei Gruppen geordnet: **Verein**, **Kalender** und **Ressource**.

1. Hake in der Spalte deiner Rolle an, was die Rolle dürfen soll.
2. Klicke auf **Änderungen speichern**. Mit **Verwerfen** nimmst du sie zurück.

- Die vier Standard-Rollen sind fest und lassen sich nicht ändern. Nur eigene Rollen kannst du bearbeiten, umbenennen und löschen.
- Manche Berechtigungen brauchen andere. **Termine veröffentlichen** setzt zum Beispiel **Termine bearbeiten** voraus. Die nötigen Berechtigungen werden automatisch mit angehakt und sind gesperrt. Ein Hinweis nennt, wofür sie gebraucht werden.
- Rechte addieren sich nur: Es gibt keine Berechtigung, die etwas wegnimmt.

## Rollen einem Mitglied geben

Ein Mitglied kann mehrere Rollen haben. Seine Berechtigungen sind alles zusammen, was die Rollen erlauben. Nichts wird abgezogen.

1. Öffne **Verein verwalten** und den Reiter **Mitglieder**.
2. Klicke in der Zeile der Person auf **Rollen**.
3. Wähle alle Rollen der Person und klicke auf **Rollen speichern**.

![Dialog „Rollen“ eines Mitglieds mit der Liste aller Rollen](shot:member-roles-dialog)

:::note
Die Rolle **Admin** können nur Admins vergeben. Die Rolle **Mitglied** hat jede Person im Verein, sie lässt sich nicht entfernen.
:::

Mehr zur Mitgliederliste unter [Mitglieder](help:team/members).

## Berechtigungen nur für einen Kalender oder eine Ressource ergänzen

Berechtigungen für Kalender und Ressourcen gelten standardmäßig für **alle** Kalender und **alle** Ressourcen. Du kannst sie für einen einzelnen Kalender oder eine einzelne Ressource nur **ergänzen**, nicht einschränken. Das passt zum Beispiel für jemanden, der nur den Kalender der Jugendgruppe pflegen soll.

Es gibt drei Wege:

- Öffne die **Einstellungen** des Kalenders und den Tab **Berechtigungen**, siehe [Berechtigungen pro Kalender](help:organize/calendar-permissions).
- Öffne beim Bearbeiten einer Ressource den Bereich **Berechtigungen**, siehe [Ressourcen](help:organize/resources).
- Wähle auf der Seite **Rollen** bei **Gilt für** einen einzelnen Kalender oder eine einzelne Ressource.

Was eine Rolle ohnehin für alle Kalender oder Ressourcen darf, ist dort abgehakt und gesperrt.

## Rolle umbenennen oder löschen

Klicke in der Matrix beim Namen der eigenen Rolle auf das Umbenennen- oder Löschen-Symbol. Beim Löschen siehst du, wie viele Mitglieder die Rolle haben. Sie behalten ihre übrigen Rollen.

## Wenn es nicht geht

:::warning
Mindestens eine Person im Verein muss die Rolle **Admin** behalten. Auch einen Verein löschen darf nur ein Admin, siehe [Verein löschen](help:settings/delete-club).
:::

## Siehe auch

- [Rollen im Verein](help:getting-started/roles)
- [Mitglieder](help:team/members)
- [Einladungen](help:team/invitations)
