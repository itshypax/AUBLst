-- Wird vor dem Webserver-Start oder mit backend/bin/maintenance.php migrate eingespielt.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS mods (
  mod_id VARCHAR(255) PRIMARY KEY,
  name VARCHAR(255),
  map_image LONGBLOB,
  mime_type VARCHAR(128) DEFAULT 'image/png',
  meters_per_world_unit DOUBLE NOT NULL DEFAULT 0.1,
  routing_graph LONGTEXT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS sessions (
  id INT AUTO_INCREMENT PRIMARY KEY,
  token VARCHAR(10) NOT NULL UNIQUE,
  pin VARCHAR(10) NULL,
  mod_id VARCHAR(255) NULL,
  min_x DOUBLE DEFAULT 0,
  min_y DOUBLE DEFAULT 0,
  max_x DOUBLE DEFAULT 1000,
  max_y DOUBLE DEFAULT 1000,
  monitor_show_hospital_capacity TINYINT(1) NOT NULL DEFAULT 0,
  revision BIGINT UNSIGNED NOT NULL DEFAULT 0,
  position_revision BIGINT UNSIGNED NOT NULL DEFAULT 0,
  sync_fingerprint CHAR(64) NULL,
  sync_fingerprint_at TIMESTAMP NULL,
  last_activity_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_sessions_activity (last_activity_at),
  CONSTRAINT fk_sessions_mod FOREIGN KEY (mod_id) REFERENCES mods(mod_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS players (
  id INT AUTO_INCREMENT PRIMARY KEY,
  session_id INT NOT NULL,
  player_uid VARCHAR(255) NOT NULL,
  name VARCHAR(255),
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_player (session_id, player_uid),
  CONSTRAINT fk_players_session FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vehicles (
  id INT AUTO_INCREMENT PRIMARY KEY,
  session_id INT NOT NULL,
  game_vehicle_id VARCHAR(255) NOT NULL,
  name VARCHAR(255),
  type VARCHAR(255),
  modes VARCHAR(255),
  mode VARCHAR(255) NULL,
  lanes CHAR(2) NULL,
  x DOUBLE,
  y DOUBLE,
  status INT,
  game_status INT NULL,
  unavailable_override TINYINT(1) NOT NULL DEFAULT 0,
  alarm_from_status INT NULL,
  cancel_requested_at DATETIME NULL,
  assigned_player_id INT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_vehicle (session_id, game_vehicle_id),
  INDEX idx_session (session_id),
  CONSTRAINT fk_vehicles_session FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE,
  CONSTRAINT fk_vehicles_player FOREIGN KEY (assigned_player_id) REFERENCES players(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vehicle_status_history (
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
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS hospitals (
  id INT AUTO_INCREMENT PRIMARY KEY,
  session_id INT NOT NULL,
  game_hospital_id VARCHAR(255) NOT NULL,
  name VARCHAR(255),
  x DOUBLE,
  y DOUBLE,
  icu_total INT DEFAULT 0,
  icu_available INT DEFAULT 0,
  ward_total INT DEFAULT 0,
  ward_available INT DEFAULT 0,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_hospital (session_id, game_hospital_id),
  CONSTRAINT fk_hospitals_session FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS hospital_reservations (
  id INT AUTO_INCREMENT PRIMARY KEY,
  session_id INT NOT NULL,
  vehicle_id INT NOT NULL,
  hospital_id INT NOT NULL,
  bed_type ENUM('ward','icu') NOT NULL,
  status ENUM('reserved','arrived') NOT NULL DEFAULT 'reserved',
  baseline_available INT NOT NULL DEFAULT 0,
  assigned_by ENUM('dispatch','orgl') NOT NULL DEFAULT 'dispatch',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  arrived_at TIMESTAMP NULL,
  UNIQUE KEY uniq_hospital_reservation_vehicle (session_id, vehicle_id),
  INDEX idx_hospital_reservation_capacity (session_id, hospital_id, bed_type, status),
  CONSTRAINT fk_hospital_reservation_session FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE,
  CONSTRAINT fk_hospital_reservation_vehicle FOREIGN KEY (vehicle_id) REFERENCES vehicles(id) ON DELETE CASCADE,
  CONSTRAINT fk_hospital_reservation_hospital FOREIGN KEY (hospital_id) REFERENCES hospitals(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS events (
  id INT AUTO_INCREMENT PRIMARY KEY,
  session_id INT NOT NULL,
  game_event_id VARCHAR(255) NULL,
  name VARCHAR(255),
  x DOUBLE,
  y DOUBLE,
  status ENUM('active','completed','canceled') DEFAULT 'active',
  created_by ENUM('game','frontend') DEFAULT 'game',
  assigned_player_id INT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_event_game (session_id, game_event_id),
  INDEX idx_session_status (session_id, status),
  CONSTRAINT fk_events_session FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE,
  CONSTRAINT fk_events_player FOREIGN KEY (assigned_player_id) REFERENCES players(id) ON DELETE SET NULL
) ENGINE=InnoDB;

ALTER TABLE events AUTO_INCREMENT = 1000;

CREATE TABLE IF NOT EXISTS assignments (
  id INT AUTO_INCREMENT PRIMARY KEY,
  session_id INT NOT NULL,
  event_id INT NOT NULL,
  vehicle_id INT NOT NULL,
  assigned_player_id INT NULL,
  status ENUM('enroute','on_scene','completed','canceled') DEFAULT 'enroute',
  last_position_sample_at TIMESTAMP(6) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_assignment (event_id, vehicle_id),
  INDEX idx_session_event (session_id, event_id),
  CONSTRAINT fk_asg_session FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE,
  CONSTRAINT fk_asg_event FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE CASCADE,
  CONSTRAINT fk_asg_vehicle FOREIGN KEY (vehicle_id) REFERENCES vehicles(id) ON DELETE CASCADE,
  CONSTRAINT fk_asg_player FOREIGN KEY (assigned_player_id) REFERENCES players(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS event_leaders (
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
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS notes (
  id INT AUTO_INCREMENT PRIMARY KEY,
  session_id INT NOT NULL,
  event_id INT NOT NULL,
  content TEXT,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_session_note (session_id, event_id),
  UNIQUE KEY uniq_note_game (session_id, event_id),
  CONSTRAINT nt_asg_session FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE,
  CONSTRAINT nt_asg_event FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS event_feedback (
  id INT AUTO_INCREMENT PRIMARY KEY,
  session_id INT NOT NULL,
  event_id INT NOT NULL,
  content TEXT NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_event_feedback (session_id, event_id, created_at, id),
  CONSTRAINT fk_event_feedback_session FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE,
  CONSTRAINT fk_event_feedback_event FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS event_journal (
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
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vehicle_position_history (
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
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS commands (
  id INT AUTO_INCREMENT PRIMARY KEY,
  session_id INT NOT NULL,
  type ENUM('move','alarm','assign','unassign','event_delete','event_create','game_command') NOT NULL,
  payload JSON NOT NULL,
  processed TINYINT(1) DEFAULT 0,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  processed_at TIMESTAMP NULL,
  INDEX idx_session_processed (session_id, processed, id),
  CONSTRAINT fk_commands_session FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS alarm_history (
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
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS speech_request_occurrences (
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
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS activity_logs (
  id INT AUTO_INCREMENT PRIMARY KEY,
  session_id INT NOT NULL,
  type ENUM('global','event','vehicle') NOT NULL,
  entity_id VARCHAR(255) NULL,
  event_id INT NULL,
  message VARCHAR(20) NOT NULL,
  occurrence_id INT UNSIGNED NULL DEFAULT 0,
  long_message VARCHAR(512) NOT NULL,
  state ENUM('active','inactive','disabled') NOT NULL,
  acknowledged TINYINT(1) NOT NULL DEFAULT 0,
  meta JSON NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP(6) DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  INDEX idx_session (session_id, id),
  INDEX idx_session_updated (session_id, updated_at, id),
  UNIQUE KEY uniq_activity_log_occurrence (session_id, entity_id, message, occurrence_id),
  CONSTRAINT fk_logs_session FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS clock (
  session_id INT NOT NULL PRIMARY KEY,
  time_hours TINYINT(1) DEFAULT 0,
  time_minutes TINYINT(1) DEFAULT 0
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS auth_rate_limits (
  client_key CHAR(64) PRIMARY KEY,
  failures SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  window_started_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  blocked_until TIMESTAMP NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_auth_rate_limit_cleanup (updated_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS anonymous_metrics (
  metric_day DATE NOT NULL,
  metric_name VARCHAR(64) NOT NULL,
  sample_count INT UNSIGNED NOT NULL DEFAULT 0,
  value_sum DOUBLE NOT NULL DEFAULT 0,
  value_max DOUBLE NOT NULL DEFAULT 0,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (metric_day, metric_name)
) ENGINE=InnoDB;

-- Arbeitsansichten der Leitstelle, unabhängig von Sitzungen, per Code teilbar
CREATE TABLE IF NOT EXISTS layouts (
  id INT AUTO_INCREMENT PRIMARY KEY,
  code CHAR(6) NOT NULL UNIQUE,
  name VARCHAR(60) NOT NULL,
  mod_id VARCHAR(255) NULL,
  layout LONGTEXT NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_layouts_updated (updated_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS session_log (
  id INT AUTO_INCREMENT PRIMARY KEY,
  session_id INT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  level ENUM('info','good','warn','bad') NOT NULL,
  text VARCHAR(500) NOT NULL,
  INDEX idx_session_log_session (session_id, created_at),
  INDEX idx_session_log_created (created_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS session_crashes (
  id INT AUTO_INCREMENT PRIMARY KEY,
  session_id INT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  size INT NOT NULL,
  log MEDIUMBLOB NOT NULL,
  INDEX idx_session_crash_session (session_id),
  INDEX idx_session_crash_created (created_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS stat_sessions (
  session_id INT PRIMARY KEY,
  mod_id VARCHAR(255) NULL,
  started_at DATETIME NOT NULL,
  last_activity_at DATETIME NOT NULL,
  players INT NOT NULL DEFAULT 0,
  INDEX idx_stat_sessions_started (started_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS stat_events (
  event_id INT PRIMARY KEY,
  session_id INT NOT NULL,
  name VARCHAR(255) NULL,
  created_at DATETIME NOT NULL,
  duration_s INT NULL,
  INDEX idx_stat_events_created (created_at),
  INDEX idx_stat_events_session (session_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS stat_alarms (
  alarm_id INT PRIMARY KEY,
  session_id INT NOT NULL,
  event_id INT NULL,
  game_vehicle_id VARCHAR(255) NOT NULL,
  created_at DATETIME NOT NULL,
  INDEX idx_stat_alarms_created (created_at),
  INDEX idx_stat_alarms_event (event_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS mod_channels (
  id INT AUTO_INCREMENT PRIMARY KEY,
  mod_id VARCHAR(64) NOT NULL,
  name VARCHAR(40) NOT NULL,
  is_public TINYINT(1) NOT NULL DEFAULT 0,
  discord_role_id VARCHAR(20) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_mod_channel (mod_id, name)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS mod_channel_codes (
  id INT AUTO_INCREMENT PRIMARY KEY,
  channel_id INT NOT NULL,
  label VARCHAR(60) NOT NULL,
  code_hash CHAR(64) NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  last_used_at TIMESTAMP NULL DEFAULT NULL,
  UNIQUE KEY uniq_mod_channel_code (code_hash),
  CONSTRAINT fk_mod_channel_code_channel FOREIGN KEY (channel_id) REFERENCES mod_channels(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS mod_versions (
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
  discord_error VARCHAR(500) NULL,
  UNIQUE KEY uniq_mod_channel_version (channel_id, version),
  INDEX idx_mod_version_number (mod_id, version),
  INDEX idx_mod_version_channel (channel_id, status, published_at),
  CONSTRAINT fk_mod_version_channel FOREIGN KEY (channel_id) REFERENCES mod_channels(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS mod_files (
  sha256 CHAR(64) PRIMARY KEY,
  size BIGINT NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS mod_uploads (
  sha256 CHAR(64) PRIMARY KEY,
  size BIGINT NOT NULL,
  chunk_size INT NOT NULL,
  received TEXT NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS hub_login_requests (
  state CHAR(64) PRIMARY KEY,
  port INT NOT NULL,
  hub_state CHAR(32) NOT NULL,
  join_guild TINYINT(1) NOT NULL DEFAULT 0,
  code_hash CHAR(64) NULL,
  discord_id VARCHAR(20) NULL,
  expires_at DATETIME NOT NULL,
  UNIQUE KEY uniq_hub_login_code (code_hash)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS hub_logins (
  token_hash CHAR(64) PRIMARY KEY,
  discord_id VARCHAR(20) NOT NULL,
  created_at DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  last_used_at DATETIME NULL,
  INDEX idx_hub_login_user (discord_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS discord_users (
  discord_id VARCHAR(20) PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  roles TEXT NOT NULL,
  roles_checked_at DATETIME NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS admin_sessions (
  token_hash CHAR(64) PRIMARY KEY,
  discord_id VARCHAR(20) NOT NULL,
  created_at DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  INDEX idx_admin_session_user (discord_id)
) ENGINE=InnoDB;
