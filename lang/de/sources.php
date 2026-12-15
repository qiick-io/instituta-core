<?php

declare(strict_types=1);

return [
    'move_syncing' => 'Warte, bis die laufende Synchronisierung abgeschlossen ist, und verschiebe dann die Quelle.',
    'move_in_progress' => 'Warte, bis das Verschieben der Quelle abgeschlossen ist.',
    'move_queued' => 'Die Quelle wird im Hintergrund verschoben. Bis dahin bleiben ihre Inhalte im aktuellen Geltungsbereich.',
    'move_failed' => 'Das Verschieben ist fehlgeschlagen. Die Quelle bleibt im aktuellen Geltungsbereich. Prüfe den Grund und versuche es mit demselben Ziel erneut.',
    'move_stalled' => 'Das Verschieben wartet auf einen erneuten Start. Die Quelle bleibt im aktuellen Geltungsbereich.',
    'move_retry_destination' => 'Wiederhole den fehlgeschlagenen Vorgang mit dem ursprünglichen Ziel.',
    'move_scope_changed' => 'Der Bereich der Quelle hat sich geändert. Öffne ihre Einstellungen erneut und prüfe die Verschiebung.',
    'moved' => 'Quelle verschoben.',
    'added_to_destination' => 'Quelle zum gewählten Ziel hinzugefügt. Die erste Synchronisierung wurde eingeplant.',
    'credential_required' => 'Dieses Repository benötigt Git-Anmeldedaten. Wähle vorhandene Anmeldedaten oder füge welche hinzu.',
    'credential_required_named' => 'Dieses Repository benötigt Git-Anmeldedaten. Wähle :name oder füge Anmeldedaten hinzu.',
    'invalid_branch' => 'Wähle einen Branch oder Tag, der in diesem Repository existiert.',
    'invalid_folder' => 'Wähle einen Ordner, der in diesem Branch existiert.',
    'invalid_local_folder' => 'Wähle einen Ordner in einem erlaubten Importverzeichnis.',
    'wrong_source_type' => 'Wähle den Quelltyp, der zu diesem Git-Host passt.',
    'check_again' => 'Prüfe den Zugriff erneut, um fortzufahren.',
    'fine_grained_token' => 'Füge ein detailliert berechtigtes GitHub-Token mit Lesezugriff auf Repository-Inhalte ein.',
    'approved_repository_link' => 'Gib den HTTPS- oder SSH-Link zu einem erlaubten Git-Repository ein.',
    'share_company_only' => 'Die Freigabe ist für Quellen auf Unternehmensebene verfügbar.',
];
