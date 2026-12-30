-- MRO CRM Ticketing: MLE/MQP approval foundation
-- Review on staging first and take a database backup before applying.
ALTER TABLE users MODIFY role ENUM('admin','gmf_staff','mle','mqp','customer') NOT NULL DEFAULT 'gmf_staff';

CREATE TABLE IF NOT EXISTS po_ticket_approvals (
  id BIGINT NOT NULL AUTO_INCREMENT,
  ticket_id INT NOT NULL,
  approval_stage ENUM('mle','mqp') NOT NULL,
  status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  approver_user_id INT DEFAULT NULL,
  note TEXT DEFAULT NULL,
  decided_at TIMESTAMP NULL DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_po_ticket_stage (ticket_id, approval_stage),
  KEY idx_po_approval_status (approval_stage,status),
  CONSTRAINT fk_po_approval_ticket FOREIGN KEY (ticket_id) REFERENCES crm_tickets(id) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_po_approval_user FOREIGN KEY (approver_user_id) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
