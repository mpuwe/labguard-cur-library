-- =====================================================================
-- LabGuard — Catholic University of Rwanda (CUR) Library System
-- MySQL / MariaDB Database Schema (compatible with XAMPP & InfinityFree)
-- =====================================================================

CREATE TABLE IF NOT EXISTS admins (
  id INT AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(50) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS books (
  id INT AUTO_INCREMENT PRIMARY KEY,
  title VARCHAR(200) NOT NULL,
  author VARCHAR(150) NOT NULL,
  total_copies INT NOT NULL DEFAULT 1,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS students (
  id INT AUTO_INCREMENT PRIMARY KEY,
  full_name VARCHAR(150) NOT NULL,
  class_grade VARCHAR(120) NOT NULL,
  max_books TINYINT NOT NULL DEFAULT 2,
  manual_blacklist TINYINT(1) NOT NULL DEFAULT 0,
  review_note VARCHAR(255) DEFAULT '',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS loans (
  id INT AUTO_INCREMENT PRIMARY KEY,
  student_id INT NOT NULL,
  book_id INT NOT NULL,
  borrowed_date DATE NOT NULL,
  expected_return_date DATE NOT NULL,
  status ENUM('in_use', 'returned', 'lost') NOT NULL DEFAULT 'in_use',
  returned_date DATE NULL,
  marked_lost_date DATE NULL,
  payment_deadline DATE NULL,
  payment_status ENUM('pending', 'deadline', 'paid') NULL,
  paid_date DATE NULL,
  paid_after_deadline TINYINT(1) NOT NULL DEFAULT 0,
  lost_note VARCHAR(255) DEFAULT '',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_loans_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE RESTRICT,
  CONSTRAINT fk_loans_book FOREIGN KEY (book_id) REFERENCES books(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Default Librarian Account (password: admin123)
-- api.php automatically upgrades this to a secure bcrypt hash on first login
INSERT IGNORE INTO admins (username, password_hash)
VALUES ('librarian', 'admin123');

-- Sample Books for CUR Library
INSERT INTO books (title, author, total_copies) VALUES
  ('Introduction to Algorithms', 'Thomas H. Cormen', 6),
  ('Organic Chemistry', 'Paula Yurkanis Bruice', 5),
  ('Clean Code', 'Robert C. Martin', 4),
  ('Principles of Economics', 'N. Gregory Mankiw', 5),
  ('Campbell Biology', 'Lisa A. Urry', 6),
  ('University Physics', 'Hugh D. Young', 4);

-- Sample Students (Full Name + Class/Grade only)
INSERT INTO students (full_name, class_grade, max_books, manual_blacklist, review_note) VALUES
  ('Amina Ndayisaba', 'Year 2 — Computer Science', 2, 0, ''),
  ('Daniel Okafor', 'Year 1 — Science', 2, 0, ''),
  ('Priya Deshmukh', 'Year 3 — Biology', 2, 0, ''),
  ('Jean-Paul Habimana', 'Year 3 — Economics', 2, 0, ''),
  ('Grace Wanjiku', 'Year 1 — Physics', 1, 0, 'Paid after deadline — restricted to 1 book starting from review.'),
  ('Samuel Mensah', 'Year 2 — Computer Science', 2, 0, '');

-- Sample Loans covering In Use, Lost & Waiting, Lost & Blacklisted, Paid Late, and Returned
INSERT INTO loans (student_id, book_id, borrowed_date, expected_return_date, status, returned_date, marked_lost_date, payment_deadline, payment_status, paid_date, paid_after_deadline, lost_note) VALUES
  (1, 1, DATE_SUB(CURDATE(), INTERVAL 5 DAY), DATE_ADD(CURDATE(), INTERVAL 9 DAY), 'in_use', NULL, NULL, NULL, NULL, NULL, 0, ''),
  (1, 3, DATE_SUB(CURDATE(), INTERVAL 2 DAY), DATE_ADD(CURDATE(), INTERVAL 12 DAY), 'in_use', NULL, NULL, NULL, NULL, NULL, 0, ''),
  (2, 2, DATE_SUB(CURDATE(), INTERVAL 6 DAY), DATE_ADD(CURDATE(), INTERVAL 8 DAY), 'in_use', NULL, NULL, NULL, NULL, NULL, 0, ''),
  (3, 5, DATE_SUB(CURDATE(), INTERVAL 18 DAY), DATE_SUB(CURDATE(), INTERVAL 4 DAY), 'lost', NULL, DATE_SUB(CURDATE(), INTERVAL 2 DAY), DATE_ADD(CURDATE(), INTERVAL 5 DAY), 'pending', NULL, 0, 'Student informed to pay before deadline.'),
  (4, 4, DATE_SUB(CURDATE(), INTERVAL 30 DAY), DATE_SUB(CURDATE(), INTERVAL 16 DAY), 'lost', NULL, DATE_SUB(CURDATE(), INTERVAL 14 DAY), DATE_SUB(CURDATE(), INTERVAL 3 DAY), 'deadline', NULL, 0, 'Missed payment deadline — blacklisted pending librarian review.'),
  (5, 6, DATE_SUB(CURDATE(), INTERVAL 40 DAY), DATE_SUB(CURDATE(), INTERVAL 26 DAY), 'lost', NULL, DATE_SUB(CURDATE(), INTERVAL 24 DAY), DATE_SUB(CURDATE(), INTERVAL 15 DAY), 'paid', DATE_SUB(CURDATE(), INTERVAL 10 DAY), 1, 'Paid late; librarian reviewed and allowed 1 book limit.'),
  (6, 1, DATE_SUB(CURDATE(), INTERVAL 15 DAY), DATE_SUB(CURDATE(), INTERVAL 1 DAY), 'returned', DATE_SUB(CURDATE(), INTERVAL 3 DAY), NULL, NULL, NULL, NULL, 0, '');
