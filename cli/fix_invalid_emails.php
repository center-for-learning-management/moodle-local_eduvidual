<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.
// Bereinigt Konten mit ungültiger E-Mail-Adresse:
// 1. Konten, bei deren Excel-Import die Formel statt der E-Mail-Adresse gespeichert wurde, und die nie benutzt wurden: löschen.
// 2. Alle anderen ungültigen E-Mail-Adressen: korrigieren, wenn das eindeutig ist, sonst nur auflisten.
// https://github.com/center-for-learning-management/eduvidual-src/issues/3266
//
// Standardmäßig wird ein Dry-Run gemacht (nichts wird geschrieben); --execute schreibt tatsächlich.
// Usage:
//   php local/eduvidual/cli/fix_invalid_emails.php             (dry-run: nur Ausgabe)
//   php local/eduvidual/cli/fix_invalid_emails.php --execute   (tatsächlich löschen und korrigieren)

define('CLI_SCRIPT', true);
require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->dirroot . '/user/lib.php');

[$options] = cli_get_params(['execute' => false]);

$execute = (bool)$options['execute'];

if (!$execute) {
    cli_writeln('DRY-RUN mode — no data will be written. Use --execute to actually delete and change the accounts.');
}

cli_heading('Formel als E-Mail-Adresse');
$stats = ['gelöscht' => 0, 'übersprungen' => 0, 'fehlgeschlagen' => 0];
// Mit einem Apostroph davor speichert Excel die Formel als Text.
$users = $DB->get_records_select(
    'user',
    'deleted = 0 AND (email LIKE ? OR email LIKE ? OR username LIKE ? OR username LIKE ?)',
    ['=%', "'=%", '=%', "'=%"],
    'id'
);
foreach ($users as $user) {
    $line = "{$user->id} | {$user->firstname} {$user->lastname} | {$user->email} | angelegt " . date('Y-m-d', $user->timecreated);

    // Benutzte oder mit dem BiP verknüpfte Konten gehören jemandem, die müssen händisch korrigiert werden.
    if (
        $user->firstaccess || $user->lastaccess || $user->lastlogin || $user->currentlogin
        || $DB->record_exists('auth_shibboleth_link', ['userid' => $user->id])
    ) {
        $stats['übersprungen']++;
        cli_writeln("{$line} | ÜBERSPRUNGEN: Konto wurde benutzt oder ist verknüpft");
        continue;
    }

    if ($execute && !delete_user($user)) {
        $stats['fehlgeschlagen']++;
        cli_writeln("{$line} | FEHLER beim Löschen");
        continue;
    }
    $stats['gelöscht']++;
    cli_writeln("{$line} | löschen");
}
cli_writeln(json_encode($stats, JSON_UNESCAPED_UNICODE));

cli_heading('Ungültige E-Mail-Adressen');
$stats = ['korrigiert' => 0, 'händisch' => 0, 'fehlgeschlagen' => 0];
$users = [];
$rs = $DB->get_recordset_select('user', "deleted = 0 AND email <> '' AND id <> ?", [$CFG->siteguest], 'id', 'id, username, email, lastaccess');
foreach ($rs as $user) {
    if (!validate_email($user->email)) {
        $users[] = $user;
    }
}
$rs->close();

foreach ($users as $user) {
    // Nur korrigieren, was eindeutig ist: Leerzeichen am Rand und neben . oder @, unsichtbare Zeichen
    // und der Vorname zwischen dem letzten + und dem @.
    // Andere Zeichen (z.B. Umlaute vor dem +) nicht ersetzen, denn das könnte die E-Mail-Adresse einer anderen Person ergeben,
    // die dann über "Passwort vergessen" in das Konto kommt.
    $newemail = preg_replace('!^\s+|\s+$|\s+(?=[.@])|(?<=[.@])\s+|[\p{Cc}\p{Cf}]!u', '', $user->email);
    $newemail = preg_replace_callback(
        '!\+([^+@]*)@!u',
        fn($matches) => '+' . \auth_shibboleth_link\lib::clean_email_suffix($matches[1]) . '@',
        $newemail
    );
    $line = "{$user->id} | {$user->email} | " . ($user->lastaccess ? 'zuletzt benutzt ' . date('Y-m-d', $user->lastaccess) : 'nie benutzt');

    if (!validate_email($newemail)) {
        $stats['händisch']++;
        cli_writeln("{$line} | HÄNDISCH: richtige Adresse ist nicht eindeutig");
        continue;
    }
    if ($DB->record_exists_select('user', 'id <> ? AND deleted = 0 AND (username = ? OR email = ?)', [$user->id, $newemail, $newemail])) {
        $stats['händisch']++;
        cli_writeln("{$line} | HÄNDISCH: {$newemail} wird schon von einem anderen Konto verwendet");
        continue;
    }

    if ($execute) {
        $update = (object)['id' => $user->id, 'email' => $newemail];
        if ($user->username === $user->email) {
            $update->username = $newemail;
        }
        try {
            user_update_user($update, false);
        } catch (\Exception $e) {
            $stats['fehlgeschlagen']++;
            cli_writeln("{$line} | FEHLER: {$e->getMessage()}");
            continue;
        }
    }
    $stats['korrigiert']++;
    cli_writeln("{$line} | korrigieren auf {$newemail}");
}
cli_writeln(json_encode($stats, JSON_UNESCAPED_UNICODE));
