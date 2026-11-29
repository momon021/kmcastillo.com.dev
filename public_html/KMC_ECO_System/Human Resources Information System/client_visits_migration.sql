USE kmc_hris;
CREATE TABLE IF NOT EXISTS client_visits (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  employee_id INT UNSIGNED NULL,
  time_in DATETIME NOT NULL,
  time_in_lat DECIMAL(10,7) NOT NULL,
  time_in_lng DECIMAL(10,7) NOT NULL,
  time_in_accuracy DECIMAL(10,2) NULL,
  time_out DATETIME NULL,
  time_out_lat DECIMAL(10,7) NULL,
  time_out_lng DECIMAL(10,7) NULL,
  time_out_accuracy DECIMAL(10,2) NULL,
  remarks VARCHAR(500) NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_visit_user_time(user_id,time_in),
  CONSTRAINT fk_visit_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_visit_employee FOREIGN KEY(employee_id) REFERENCES employees(id) ON DELETE SET NULL
) ENGINE=InnoDB;
