-- Admin: ML retrain tracking + services catalog
-- Safe to re-run (IF NOT EXISTS / INSERT IGNORE).

CREATE TABLE IF NOT EXISTS services (
  id INT AUTO_INCREMENT PRIMARY KEY,
  key_name VARCHAR(40) NOT NULL UNIQUE,
  display_name VARCHAR(100) NOT NULL,
  description VARCHAR(255) DEFAULT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  deactivated_at DATETIME DEFAULT NULL
);

INSERT IGNORE INTO services (key_name, display_name) VALUES
  ('general', 'General goods'), ('coldchain', 'Cold chain'),
  ('heavy', 'Heavy equipment'), ('hazardous', 'Hazardous'),
  ('electronics', 'Electronics'), ('perishable', 'Perishable'),
  ('construction', 'Construction materials');

CREATE TABLE IF NOT EXISTS ml_training_runs (
  id INT AUTO_INCREMENT PRIMARY KEY,
  started_at DATETIME DEFAULT NULL,
  finished_at DATETIME DEFAULT NULL,
  status ENUM('queued','running','done','error') NOT NULL DEFAULT 'queued',
  trigger_reason VARCHAR(255) DEFAULT NULL,
  rows_trained INT DEFAULT NULL,
  mae DECIMAL(12,2) DEFAULT NULL,
  r2 DECIMAL(6,4) DEFAULT NULL,
  log LONGTEXT
);

INSERT IGNORE INTO settings (name, value) VALUES
  ('ml_retrain_threshold', '200'),
  ('ml_last_trained_booking_count', '0'),
  ('ml_last_trained_at', '');
