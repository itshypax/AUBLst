<?php
declare(strict_types=1);

function migration_definitions(): array {
    return [
        '2026080901_hospital_reservations' => static function (PDO $pdo): void {
            $pdo->exec("CREATE TABLE IF NOT EXISTS hospital_reservations (
                id INT AUTO_INCREMENT PRIMARY KEY,
                session_id INT NOT NULL,
                vehicle_id INT NOT NULL,
                hospital_id INT NOT NULL,
                bed_type ENUM('ward','icu') NOT NULL,
                status ENUM('reserved','arrived') NOT NULL DEFAULT 'reserved',
                baseline_available INT NOT NULL DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                arrived_at TIMESTAMP NULL,
                UNIQUE KEY uniq_hospital_reservation_vehicle (session_id, vehicle_id),
                INDEX idx_hospital_reservation_capacity (session_id, hospital_id, bed_type, status),
                CONSTRAINT fk_hospital_reservation_session FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE,
                CONSTRAINT fk_hospital_reservation_vehicle FOREIGN KEY (vehicle_id) REFERENCES vehicles(id) ON DELETE CASCADE,
                CONSTRAINT fk_hospital_reservation_hospital FOREIGN KEY (hospital_id) REFERENCES hospitals(id) ON DELETE CASCADE
            ) ENGINE=InnoDB");
        },
        '2026080902_alarm_history' => static function (PDO $pdo): void {
            $pdo->exec("CREATE TABLE IF NOT EXISTS alarm_history (
                id INT AUTO_INCREMENT PRIMARY KEY,
                session_id INT NOT NULL,
                command_id INT NULL,
                event_id INT NULL,
                event_name VARCHAR(255) NULL,
                vehicle_id INT NULL,
                game_vehicle_id VARCHAR(255) NOT NULL,
                vehicle_name VARCHAR(255) NULL,
                assigned_player_id INT NULL,
                player_name VARCHAR(255) NULL,
                mode VARCHAR(255) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_alarm_history_command (command_id),
                INDEX idx_alarm_history_session (session_id, created_at, id),
                INDEX idx_alarm_history_event (session_id, event_id, created_at),
                INDEX idx_alarm_history_vehicle (session_id, vehicle_id, created_at),
                CONSTRAINT fk_alarm_history_session FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE
            ) ENGINE=InnoDB");
        },
        '2026080903_activity_log_cursor' => static function (PDO $pdo): void {
            if (!database_index_exists($pdo, 'activity_logs', 'idx_session_updated')) {
                $pdo->exec('ALTER TABLE activity_logs ADD INDEX idx_session_updated (session_id, updated_at, id)');
            }
        },
        '2026081001_auth_rate_limits' => static function (PDO $pdo): void {
            $pdo->exec("CREATE TABLE IF NOT EXISTS auth_rate_limits (
                client_key CHAR(64) PRIMARY KEY,
                failures SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                window_started_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                blocked_until TIMESTAMP NULL,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_auth_rate_limit_cleanup (updated_at)
            ) ENGINE=InnoDB");
        },
        '2026081002_mod_routing' => static function (PDO $pdo): void {
            if (!database_column_exists($pdo, 'mods', 'meters_per_world_unit')) {
                $pdo->exec('ALTER TABLE mods ADD COLUMN meters_per_world_unit DOUBLE NOT NULL DEFAULT 0.1 AFTER mime_type');
            }
            if (!database_column_exists($pdo, 'mods', 'routing_graph')) {
                $pdo->exec('ALTER TABLE mods ADD COLUMN routing_graph LONGTEXT NULL AFTER meters_per_world_unit');
            }
        },
        '2026081101_event_feedback' => static function (PDO $pdo): void {
            $pdo->exec("CREATE TABLE IF NOT EXISTS event_feedback (
                id INT AUTO_INCREMENT PRIMARY KEY,
                session_id INT NOT NULL,
                event_id INT NOT NULL,
                content TEXT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_event_feedback (session_id, event_id, created_at, id),
                CONSTRAINT fk_event_feedback_session FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE,
                CONSTRAINT fk_event_feedback_event FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE CASCADE
            ) ENGINE=InnoDB");

            $pdo->exec("INSERT INTO event_feedback (session_id, event_id, content, created_at)
                SELECT n.session_id, n.event_id, n.content, n.created_at
                FROM notes n
                WHERE n.content <> ''
                  AND NOT EXISTS (
                    SELECT 1 FROM event_feedback f
                    WHERE f.session_id = n.session_id AND f.event_id = n.event_id
                  )");
        },
        '2026081102_vehicle_status_history' => static function (PDO $pdo): void {
            $pdo->exec("CREATE TABLE IF NOT EXISTS vehicle_status_history (
                id INT AUTO_INCREMENT PRIMARY KEY,
                session_id INT NOT NULL,
                vehicle_id INT NOT NULL,
                game_vehicle_id VARCHAR(255) NOT NULL,
                vehicle_name VARCHAR(255) NULL,
                status TINYINT UNSIGNED NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_vehicle_status_session (session_id, created_at, id),
                INDEX idx_vehicle_status_vehicle (session_id, vehicle_id, created_at, id),
                CONSTRAINT fk_vehicle_status_session FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE,
                CONSTRAINT fk_vehicle_status_vehicle FOREIGN KEY (vehicle_id) REFERENCES vehicles(id) ON DELETE CASCADE
            ) ENGINE=InnoDB");

            $pdo->exec("INSERT INTO vehicle_status_history
                (session_id, vehicle_id, game_vehicle_id, vehicle_name, status, created_at)
                SELECT session_id, id, game_vehicle_id, name, status, CURRENT_TIMESTAMP
                FROM vehicles WHERE status BETWEEN 0 AND 9");
        },
        '2026081501_activity_log_microseconds' => static function (PDO $pdo): void {
            $pdo->exec('ALTER TABLE activity_logs
                MODIFY updated_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6)');
        },
        '2026081502_speech_request_occurrences' => static function (PDO $pdo): void {
            $pdo->exec("CREATE TABLE IF NOT EXISTS speech_request_occurrences (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                session_id INT NOT NULL,
                entity_id VARCHAR(255) NOT NULL,
                event_id INT NULL,
                state ENUM('active','inactive') NOT NULL DEFAULT 'active',
                active_marker TINYINT GENERATED ALWAYS AS (CASE WHEN state = 'active' THEN 1 ELSE NULL END) STORED,
                created_at TIMESTAMP(6) DEFAULT CURRENT_TIMESTAMP(6),
                updated_at TIMESTAMP(6) DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
                UNIQUE KEY uniq_active_speech_request (session_id, entity_id, active_marker),
                INDEX idx_speech_request_session (session_id, created_at, id),
                CONSTRAINT fk_speech_request_session FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE
            ) ENGINE=InnoDB");
            if (!database_column_exists($pdo, 'activity_logs', 'occurrence_id')) {
                $pdo->exec('ALTER TABLE activity_logs
                    ADD COLUMN occurrence_id INT UNSIGNED NULL DEFAULT 0 AFTER message');
            }
            if (database_index_exists($pdo, 'activity_logs', 'uniq_activity_log')) {
                $pdo->exec('ALTER TABLE activity_logs DROP INDEX uniq_activity_log');
            }
            if (!database_index_exists($pdo, 'activity_logs', 'uniq_activity_log_occurrence')) {
                $pdo->exec('ALTER TABLE activity_logs
                    ADD UNIQUE KEY uniq_activity_log_occurrence (session_id, entity_id, message, occurrence_id)');
            }
        },
        '2026081503_speech_request_lifecycle' => static function (PDO $pdo): void {
            $pdo->exec("CREATE TABLE IF NOT EXISTS speech_request_occurrences (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                session_id INT NOT NULL,
                entity_id VARCHAR(255) NOT NULL,
                event_id INT NULL,
                state ENUM('active','inactive') NOT NULL DEFAULT 'active',
                active_marker TINYINT GENERATED ALWAYS AS (CASE WHEN state = 'active' THEN 1 ELSE NULL END) STORED,
                created_at TIMESTAMP(6) DEFAULT CURRENT_TIMESTAMP(6),
                updated_at TIMESTAMP(6) DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
                UNIQUE KEY uniq_active_speech_request (session_id, entity_id, active_marker),
                INDEX idx_speech_request_session (session_id, created_at, id),
                CONSTRAINT fk_speech_request_session FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE
            ) ENGINE=InnoDB");
            $pdo->exec('UPDATE activity_logs SET occurrence_id = 0 WHERE occurrence_id > 0');
            $pdo->exec("INSERT INTO speech_request_occurrences
                (session_id, entity_id, event_id, state, created_at, updated_at)
                SELECT session_id, entity_id, MAX(event_id), 'active', MIN(created_at), MAX(updated_at)
                FROM activity_logs
                WHERE state = 'active' AND entity_id IS NOT NULL AND entity_id <> ''
                  AND (
                    LOWER(message) LIKE '%sprechwunsch%'
                    OR LOWER(long_message) LIKE '%sprechwunsch%'
                    OR LOWER(REPLACE(message, ' ', '')) IN ('5', 's5', 'status5', 'fms5')
                  )
                GROUP BY session_id, entity_id
                ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)");
            $pdo->exec("UPDATE activity_logs l
                JOIN speech_request_occurrences o
                  ON o.session_id = l.session_id AND o.entity_id = l.entity_id AND o.state = 'active'
                SET l.occurrence_id = o.id
                WHERE l.state = 'active' AND (
                    LOWER(l.message) LIKE '%sprechwunsch%'
                    OR LOWER(l.long_message) LIKE '%sprechwunsch%'
                    OR LOWER(REPLACE(l.message, ' ', '')) IN ('5', 's5', 'status5', 'fms5')
                )");
        },
        '2026081601_realtime_and_metrics' => static function (PDO $pdo): void {
            if (!database_column_exists($pdo, 'sessions', 'revision')) {
                $pdo->exec('ALTER TABLE sessions ADD COLUMN revision BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER max_y');
            }
            $pdo->exec("CREATE TABLE IF NOT EXISTS anonymous_metrics (
                metric_day DATE NOT NULL,
                metric_name VARCHAR(64) NOT NULL,
                sample_count INT UNSIGNED NOT NULL DEFAULT 0,
                value_sum DOUBLE NOT NULL DEFAULT 0,
                value_max DOUBLE NOT NULL DEFAULT 0,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (metric_day, metric_name)
            ) ENGINE=InnoDB");
        },
        '2026081602_speech_request_acknowledgement' => static function (PDO $pdo): void {
            if (!database_column_exists($pdo, 'activity_logs', 'acknowledged')) {
                $pdo->exec('ALTER TABLE activity_logs
                    ADD COLUMN acknowledged TINYINT(1) NOT NULL DEFAULT 0 AFTER state');
            }
        },
        '2026081801_event_leaders' => static function (PDO $pdo): void {
            $pdo->exec("CREATE TABLE IF NOT EXISTS event_leaders (
                id INT AUTO_INCREMENT PRIMARY KEY,
                session_id INT NOT NULL,
                event_id INT NOT NULL,
                vehicle_id INT NOT NULL,
                role ENUM('fire','medical') NOT NULL,
                source ENUM('automatic','manual') NOT NULL DEFAULT 'manual',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_event_leader_role (event_id, role),
                UNIQUE KEY uniq_event_leader_vehicle (event_id, vehicle_id),
                INDEX idx_event_leader_session (session_id, event_id),
                CONSTRAINT fk_event_leader_session FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE,
                CONSTRAINT fk_event_leader_event FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE CASCADE,
                CONSTRAINT fk_event_leader_vehicle FOREIGN KEY (vehicle_id) REFERENCES vehicles(id) ON DELETE CASCADE
            ) ENGINE=InnoDB");
        },
        '2026081802_event_leader_source' => static function (PDO $pdo): void {
            if (!database_column_exists($pdo, 'event_leaders', 'source')) {
                $pdo->exec("ALTER TABLE event_leaders
                    ADD COLUMN source ENUM('automatic','manual') NOT NULL DEFAULT 'automatic' AFTER role");
                $pdo->exec("ALTER TABLE event_leaders
                    MODIFY source ENUM('automatic','manual') NOT NULL DEFAULT 'manual'");
            }
        },
        '2026090101_monitor_hospital_capacity' => static function (PDO $pdo): void {
            if (!database_column_exists($pdo, 'sessions', 'monitor_show_hospital_capacity')) {
                $pdo->exec('ALTER TABLE sessions
                    ADD COLUMN monitor_show_hospital_capacity TINYINT(1) NOT NULL DEFAULT 0 AFTER max_y');
            }
        },
        '2026090301_runtime_performance_and_replay' => static function (PDO $pdo): void {
            if (!database_column_exists($pdo, 'sessions', 'last_activity_at')) {
                $pdo->exec('ALTER TABLE sessions
                    ADD COLUMN last_activity_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER revision');
            }
            if (!database_index_exists($pdo, 'sessions', 'idx_sessions_activity')) {
                $pdo->exec('ALTER TABLE sessions ADD INDEX idx_sessions_activity (last_activity_at)');
            }
            if (!database_column_exists($pdo, 'assignments', 'last_position_sample_at')) {
                $pdo->exec('ALTER TABLE assignments
                    ADD COLUMN last_position_sample_at TIMESTAMP(6) NULL AFTER status');
            }
            $pdo->exec("CREATE TABLE IF NOT EXISTS event_journal (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                session_id INT NOT NULL,
                event_id INT NOT NULL,
                source ENUM('dispatcher','game','system') NOT NULL,
                action_type VARCHAR(64) NOT NULL,
                summary VARCHAR(1000) NOT NULL,
                payload JSON NULL,
                created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
                INDEX idx_event_journal (session_id, event_id, created_at, id),
                CONSTRAINT fk_event_journal_session FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE,
                CONSTRAINT fk_event_journal_event FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE CASCADE
            ) ENGINE=InnoDB");
            $pdo->exec("CREATE TABLE IF NOT EXISTS vehicle_position_history (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                session_id INT NOT NULL,
                event_id INT NOT NULL,
                vehicle_id INT NOT NULL,
                x DOUBLE NOT NULL,
                y DOUBLE NOT NULL,
                status TINYINT UNSIGNED NOT NULL,
                recorded_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
                INDEX idx_position_replay (session_id, event_id, recorded_at, id),
                INDEX idx_position_vehicle (session_id, vehicle_id, recorded_at),
                CONSTRAINT fk_position_session FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE,
                CONSTRAINT fk_position_event FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE CASCADE,
                CONSTRAINT fk_position_vehicle FOREIGN KEY (vehicle_id) REFERENCES vehicles(id) ON DELETE CASCADE
            ) ENGINE=InnoDB");
        },
        '2026090401_position_revision' => static function (PDO $pdo): void {
            if (!database_column_exists($pdo, 'sessions', 'position_revision')) {
                $pdo->exec('ALTER TABLE sessions
                    ADD COLUMN position_revision BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER revision');
            }
            if (!database_column_exists($pdo, 'sessions', 'sync_fingerprint')) {
                $pdo->exec('ALTER TABLE sessions
                    ADD COLUMN sync_fingerprint CHAR(64) NULL AFTER position_revision,
                    ADD COLUMN sync_fingerprint_at TIMESTAMP NULL AFTER sync_fingerprint');
            }
        },
        '2026090402_vehicle_unavailable_override' => static function (PDO $pdo): void {
            if (!database_column_exists($pdo, 'vehicles', 'game_status')) {
                $pdo->exec('ALTER TABLE vehicles
                    ADD COLUMN game_status INT NULL AFTER status,
                    ADD COLUMN unavailable_override TINYINT(1) NOT NULL DEFAULT 0 AFTER game_status');
            }
        },
        '2026090501_layouts' => static function (PDO $pdo): void {
            $pdo->exec("CREATE TABLE IF NOT EXISTS layouts (
                  id INT AUTO_INCREMENT PRIMARY KEY,
                  code CHAR(6) NOT NULL UNIQUE,
                  name VARCHAR(60) NOT NULL,
                  mod_id VARCHAR(255) NULL,
                  layout LONGTEXT NOT NULL,
                  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                  INDEX idx_layouts_updated (updated_at)
                ) ENGINE=InnoDB");
        },
        '2026090601_vehicle_alarm_from_status' => static function (PDO $pdo): void {
            if (!database_column_exists($pdo, 'vehicles', 'alarm_from_status')) {
                $pdo->exec('ALTER TABLE vehicles ADD COLUMN alarm_from_status INT NULL AFTER unavailable_override');
            }
        },
        // Kein Fremdschlüssel: Sitzungen verfallen nach SESSION_TTL_SECONDS, ihr Log bleibt 24 Stunden.
        '2026111401_session_log' => static function (PDO $pdo): void {
            $pdo->exec("CREATE TABLE IF NOT EXISTS session_log (
                id INT AUTO_INCREMENT PRIMARY KEY,
                session_id INT NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                level ENUM('info','good','warn','bad') NOT NULL,
                text VARCHAR(500) NOT NULL,
                INDEX idx_session_log_session (session_id, created_at),
                INDEX idx_session_log_created (created_at)
            ) ENGINE=InnoDB");
        },
        '2026111402_adapter_status' => static function (PDO $pdo): void {
            if (!database_column_exists($pdo, 'sessions', 'adapter_status')) {
                $pdo->exec('ALTER TABLE sessions
                    ADD COLUMN adapter_status VARCHAR(255) NULL,
                    ADD COLUMN adapter_seen_at TIMESTAMP NULL DEFAULT NULL');
            }
        },
        // Zuständiger Spieler je Einsatz: neue Einheiten gehen an ihn, bis
        // der Disponent wechselt.
        '2026111501_event_player' => static function (PDO $pdo): void {
            if (!database_column_exists($pdo, 'events', 'assigned_player_id')) {
                $pdo->exec('ALTER TABLE events
                    ADD COLUMN assigned_player_id INT NULL,
                    ADD CONSTRAINT fk_events_player FOREIGN KEY (assigned_player_id)
                        REFERENCES players(id) ON DELETE SET NULL');
            }
        },
        // Befehle für Submods, siehe game_commands.php.
        '2026112701_game_command' => static function (PDO $pdo): void {
            $pdo->exec("ALTER TABLE commands MODIFY type
                ENUM('move','alarm','assign','unassign','event_delete','event_create','game_command') NOT NULL");
        },
        // Mod-Download, siehe actions/mod_downloads.php.
        '2026112901_mod_downloads' => static function (PDO $pdo): void {
            foreach (mod_download_tables() as $sql) $pdo->exec($sql);
        },
        // Wer die Klinik zugewiesen hat: Disponent oder OrgL im Spiel.
        '2026112910_hospital_reservation_origin' => static function (PDO $pdo): void {
            if (!database_column_exists($pdo, 'hospital_reservations', 'assigned_by')) {
                $pdo->exec("ALTER TABLE hospital_reservations
                    ADD COLUMN assigned_by ENUM('dispatch','orgl') NOT NULL DEFAULT 'dispatch' AFTER baseline_available");
            }
        },
        // Fehlgeschlagene Discord-Meldung, die Zentrale bietet dann "Erneut senden" an.
        '2026120301_mod_version_discord_error' => static function (PDO $pdo): void {
            if (!database_column_exists($pdo, 'mod_versions', 'discord_error')) {
                $pdo->exec('ALTER TABLE mod_versions ADD COLUMN discord_error VARCHAR(500) NULL AFTER published_at');
            }
        },
        // Abbruch in Status C, siehe vehicle_cancel_followup.
        '2026120501_vehicle_cancel_requested' => static function (PDO $pdo): void {
            if (!database_column_exists($pdo, 'vehicles', 'cancel_requested_at')) {
                $pdo->exec('ALTER TABLE vehicles ADD COLUMN cancel_requested_at DATETIME NULL AFTER alarm_from_status');
            }
        },
        // Spurstand der Autobahn-Schilderbrücken, siehe valid_vehicle_lanes().
        '2026120501_vehicle_lanes' => static function (PDO $pdo): void {
            if (!database_column_exists($pdo, 'vehicles', 'lanes')) {
                $pdo->exec('ALTER TABLE vehicles ADD COLUMN lanes CHAR(2) NULL AFTER modes');
            }
        },
        // Hub-Anmeldung über Discord, siehe discord.php.
        '2026120601_hub_discord_login' => static function (PDO $pdo): void {
            foreach (hub_discord_tables() as $sql) $pdo->exec($sql);
            if (!database_column_exists($pdo, 'mod_channels', 'discord_role_id')) {
                $pdo->exec('ALTER TABLE mod_channels ADD COLUMN discord_role_id VARCHAR(20) NULL AFTER code_hash');
            }
        },
        '2026120701_usage_statistics' => static function (PDO $pdo): void {
            foreach (statistics_tables() as $sql) $pdo->exec($sql);
        },
        // Anmeldung an der Zentrale über Discord, siehe actions/admin_login.php.
        '2026121001_admin_discord_login' => static function (PDO $pdo): void {
            $pdo->exec(ADMIN_SESSIONS_TABLE);
        },
        // Mehrere benannte Codes je Kanal; der bisherige Code zieht mit um. Eine Version
        // darf zusätzlich in einem zweiten Kanal stehen (Befördern), die Nummer bleibt je Kanal eindeutig.
        '2026121002_mod_release_admin' => static function (PDO $pdo): void {
            $pdo->exec(MOD_CHANNEL_CODES_TABLE);
            if (database_column_exists($pdo, 'mod_channels', 'code_hash')) {
                // IGNORE: DDL schreibt sofort fest; bricht das DROP ab, darf ein zweiter Lauf nicht am Code scheitern.
                $pdo->exec("INSERT IGNORE INTO mod_channel_codes (channel_id, label, code_hash, created_at)
                    SELECT id, 'Bisheriger Code', code_hash, created_at FROM mod_channels WHERE code_hash IS NOT NULL");
                $pdo->exec('ALTER TABLE mod_channels DROP COLUMN code_hash');
            }
            // Ein ALTER, damit es keinen Moment ohne eindeutigen Schlüssel gibt.
            $changes = [];
            if (!database_index_exists($pdo, 'mod_versions', 'idx_mod_version_number')) $changes[] = 'ADD INDEX idx_mod_version_number (mod_id, version)';
            if (database_index_exists($pdo, 'mod_versions', 'uniq_mod_version')) $changes[] = 'DROP INDEX uniq_mod_version';
            if (!database_index_exists($pdo, 'mod_versions', 'uniq_mod_channel_version')) $changes[] = 'ADD UNIQUE KEY uniq_mod_channel_version (channel_id, version)';
            if ($changes) $pdo->exec('ALTER TABLE mod_versions ' . implode(', ', $changes));
        },
        '2026122201_session_crashes' => static function (PDO $pdo): void {
            $pdo->exec(SESSION_CRASHES_TABLE);
        },
        // Vom Spiel gemeldeter Ausrückmodus, siehe vehicle_mode().
        '2026122202_vehicle_mode' => static function (PDO $pdo): void {
            if (!database_column_exists($pdo, 'vehicles', 'mode')) {
                $pdo->exec('ALTER TABLE vehicles ADD COLUMN mode VARCHAR(255) NULL AFTER modes');
            }
        },
    ];
}

// Steht auch so in schema.sql. Kein Fremdschlüssel, wie bei session_log: Das Absturz-Log
// überlebt seine Sitzung. log ist mit gzip gepackt, size die Länge davor.
const SESSION_CRASHES_TABLE = "CREATE TABLE IF NOT EXISTS session_crashes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    session_id INT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    size INT NOT NULL,
    log MEDIUMBLOB NOT NULL,
    INDEX idx_session_crash_session (session_id),
    INDEX idx_session_crash_created (created_at)
) ENGINE=InnoDB";

// Steht auch so in schema.sql.
const MOD_CHANNEL_CODES_TABLE = "CREATE TABLE IF NOT EXISTS mod_channel_codes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    channel_id INT NOT NULL,
    label VARCHAR(60) NOT NULL,
    code_hash CHAR(64) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    last_used_at TIMESTAMP NULL DEFAULT NULL,
    UNIQUE KEY uniq_mod_channel_code (code_hash),
    CONSTRAINT fk_mod_channel_code_channel FOREIGN KEY (channel_id) REFERENCES mod_channels(id) ON DELETE CASCADE
) ENGINE=InnoDB";

// Steht auch so in schema.sql.
const ADMIN_SESSIONS_TABLE = "CREATE TABLE IF NOT EXISTS admin_sessions (
    token_hash CHAR(64) PRIMARY KEY,
    discord_id VARCHAR(20) NOT NULL,
    created_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    INDEX idx_admin_session_user (discord_id)
) ENGINE=InnoDB";

// Steht auch so in schema.sql.
function mod_download_tables(): array {
    return [
        "CREATE TABLE IF NOT EXISTS mod_channels (
            id INT AUTO_INCREMENT PRIMARY KEY,
            mod_id VARCHAR(64) NOT NULL,
            name VARCHAR(40) NOT NULL,
            is_public TINYINT(1) NOT NULL DEFAULT 0,
            code_hash CHAR(64) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_mod_channel (mod_id, name),
            UNIQUE KEY uniq_mod_channel_code (code_hash)
        ) ENGINE=InnoDB",
        "CREATE TABLE IF NOT EXISTS mod_versions (
            id INT AUTO_INCREMENT PRIMARY KEY,
            channel_id INT NOT NULL,
            mod_id VARCHAR(64) NOT NULL,
            version VARCHAR(32) NOT NULL,
            folder VARCHAR(255) NOT NULL,
            base_folder VARCHAR(255) NOT NULL,
            base_label VARCHAR(60) NOT NULL,
            notes TEXT NOT NULL,
            manifest LONGBLOB NOT NULL,
            mod_hashes MEDIUMTEXT NOT NULL,
            file_count INT NOT NULL DEFAULT 0,
            total_bytes BIGINT NOT NULL DEFAULT 0,
            download_bytes BIGINT NOT NULL DEFAULT 0,
            status ENUM('draft','published','withdrawn') NOT NULL DEFAULT 'draft',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            published_at TIMESTAMP NULL DEFAULT NULL,
            UNIQUE KEY uniq_mod_version (mod_id, version),
            INDEX idx_mod_version_channel (channel_id, status, published_at),
            CONSTRAINT fk_mod_version_channel FOREIGN KEY (channel_id) REFERENCES mod_channels(id) ON DELETE CASCADE
        ) ENGINE=InnoDB",
        "CREATE TABLE IF NOT EXISTS mod_files (
            sha256 CHAR(64) PRIMARY KEY,
            size BIGINT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB",
        "CREATE TABLE IF NOT EXISTS mod_uploads (
            sha256 CHAR(64) PRIMARY KEY,
            size BIGINT NOT NULL,
            chunk_size INT NOT NULL,
            received TEXT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB",
    ];
}

// Steht auch so in schema.sql.
function hub_discord_tables(): array {
    return [
        "CREATE TABLE IF NOT EXISTS hub_login_requests (
            state CHAR(64) PRIMARY KEY,
            port INT NOT NULL,
            hub_state CHAR(32) NOT NULL,
            join_guild TINYINT(1) NOT NULL DEFAULT 0,
            code_hash CHAR(64) NULL,
            discord_id VARCHAR(20) NULL,
            expires_at DATETIME NOT NULL,
            UNIQUE KEY uniq_hub_login_code (code_hash)
        ) ENGINE=InnoDB",
        "CREATE TABLE IF NOT EXISTS hub_logins (
            token_hash CHAR(64) PRIMARY KEY,
            discord_id VARCHAR(20) NOT NULL,
            created_at DATETIME NOT NULL,
            expires_at DATETIME NOT NULL,
            last_used_at DATETIME NULL,
            INDEX idx_hub_login_user (discord_id)
        ) ENGINE=InnoDB",
        "CREATE TABLE IF NOT EXISTS discord_users (
            discord_id VARCHAR(20) PRIMARY KEY,
            name VARCHAR(100) NOT NULL,
            roles TEXT NOT NULL,
            roles_checked_at DATETIME NULL
        ) ENGINE=InnoDB",
    ];
}

function database_column_exists(PDO $pdo, string $table, string $column): bool {
    $stmt = $pdo->prepare("SELECT 1 FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ? LIMIT 1");
    $stmt->execute([$table, $column]);
    return (bool)$stmt->fetchColumn();
}

function database_index_exists(PDO $pdo, string $table, string $index): bool {
    $stmt = $pdo->prepare("SELECT 1 FROM information_schema.statistics
        WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ? LIMIT 1");
    $stmt->execute([$table, $index]);
    return (bool)$stmt->fetchColumn();
}

function run_migrations(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations (
        version VARCHAR(100) PRIMARY KEY,
        applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB");

    $applied = [];
    foreach ($pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN) as $version) {
        $applied[(string)$version] = true;
    }

    foreach (migration_definitions() as $version => $migrate) {
        if (isset($applied[$version])) continue;
        $migrate($pdo);
        $stmt = $pdo->prepare('INSERT INTO schema_migrations (version) VALUES (?)');
        $stmt->execute([$version]);
    }
}
