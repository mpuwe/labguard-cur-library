<?php
/**
 * LabGuard — Catholic University of Rwanda (CUR) Library
 * PHP + MySQL JSON API (PDO Prepared Statements + Session Auth)
 */

declare(strict_types=1);
session_start();
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/config.php';

function jsonResponse(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function getJsonBody(): array {
    $raw = file_get_contents('php://input');
    if (!$raw) return [];
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function requireAuth(): void {
    if (empty($_SESSION['labguard_admin'])) {
        jsonResponse(['error' => 'Unauthorized. Please sign in as librarian.'], 401);
    }
}

function syncExpiredDeadlines(PDO $pdo): void {
    // Automatically escalate any unpaid 'pending' lost book past its payment_deadline to 'deadline' (Blacklisted)
    $pdo->exec("
        UPDATE loans
        SET payment_status = 'deadline'
        WHERE status = 'lost'
          AND payment_status = 'pending'
          AND payment_deadline IS NOT NULL
          AND payment_deadline < CURDATE()
    ");
}

function fetchFullState(PDO $pdo): array {
    syncExpiredDeadlines($pdo);

    $books = $pdo->query("
        SELECT id, title, author, total_copies AS totalCopies
        FROM books
        ORDER BY id DESC
    ")->fetchAll();

    $students = $pdo->query("
        SELECT id, full_name AS fullName, class_grade AS classGrade,
               max_books AS maxBooks, manual_blacklist AS manualBlacklist,
               review_note AS reviewNote
        FROM students
        ORDER BY id DESC
    ")->fetchAll();

    foreach ($students as &$s) {
        $s['id'] = (string)$s['id'];
        $s['maxBooks'] = (int)$s['maxBooks'];
        $s['manualBlacklist'] = (bool)$s['manualBlacklist'];
    }
    unset($s);

    foreach ($books as &$b) {
        $b['id'] = (string)$b['id'];
        $b['totalCopies'] = (int)$b['totalCopies'];
    }
    unset($b);

    $rawLoans = $pdo->query("
        SELECT *
        FROM loans
        ORDER BY borrowed_date DESC, id DESC
    ")->fetchAll();

    $loans = [];
    foreach ($rawLoans as $row) {
        $lostInfo = null;
        if ($row['status'] === 'lost') {
            $lostInfo = [
                'markedLostDate'    => $row['marked_lost_date'],
                'paymentDeadline'   => $row['payment_deadline'],
                'paymentStatus'     => $row['payment_status'] ?: 'pending',
                'paidDate'          => $row['paid_date'],
                'paidAfterDeadline' => (bool)$row['paid_after_deadline'],
                'note'              => $row['lost_note'] ?? '',
            ];
        }
        $loans[] = [
            'id'                 => (string)$row['id'],
            'studentId'          => (string)$row['student_id'],
            'bookId'             => (string)$row['book_id'],
            'borrowedDate'       => $row['borrowed_date'],
            'expectedReturnDate' => $row['expected_return_date'],
            'status'             => $row['status'],
            'returnedDate'       => $row['returned_date'],
            'lostInfo'           => $lostInfo,
        ];
    }

    return [
        'books'    => $books,
        'students' => $students,
        'loans'    => $loans,
    ];
}

try {
    $pdo = getPDO();
    $action = $_GET['action'] ?? '';
    $body = getJsonBody();

    switch ($action) {
        case 'session':
            jsonResponse(['authenticated' => !empty($_SESSION['labguard_admin'])]);
            break;

        case 'login':
            $password = (string)($body['password'] ?? '');
            $stmt = $pdo->prepare("SELECT id, password_hash FROM admins WHERE username = 'librarian' LIMIT 1");
            $stmt->execute();
            $admin = $stmt->fetch();

            if (!$admin) {
                jsonResponse(['error' => 'Admin account not found. Import schema.sql first.'], 500);
            }

            $stored = (string)$admin['password_hash'];
            $valid = password_verify($password, $stored);

            // Smooth first-time upgrade if schema.sql stored initial plaintext 'admin123'
            if (!$valid && !str_starts_with($stored, '$2y$') && hash_equals($stored, $password)) {
                $valid = true;
                $newHash = password_hash($password, PASSWORD_DEFAULT);
                $upd = $pdo->prepare("UPDATE admins SET password_hash = ? WHERE id = ?");
                $upd->execute([$newHash, $admin['id']]);
            }

            if (!$valid) {
                jsonResponse(['error' => 'Incorrect password. Please try again.'], 401);
            }

            $_SESSION['labguard_admin'] = true;
            jsonResponse(['ok' => true, 'state' => fetchFullState($pdo)]);
            break;

        case 'logout':
            $_SESSION = [];
            session_destroy();
            jsonResponse(['ok' => true]);
            break;

        case 'change_password':
            requireAuth();
            $newPwd = trim((string)($body['password'] ?? ''));
            if (strlen($newPwd) < 4) {
                jsonResponse(['error' => 'Password must be at least 4 characters.'], 400);
            }
            $hash = password_hash($newPwd, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare("UPDATE admins SET password_hash = ? WHERE username = 'librarian'");
            $stmt->execute([$hash]);
            jsonResponse(['ok' => true]);
            break;

        case 'bootstrap':
            requireAuth();
            jsonResponse(['ok' => true, 'state' => fetchFullState($pdo)]);
            break;

        case 'add_book':
            requireAuth();
            $title = trim((string)($body['title'] ?? ''));
            $author = trim((string)($body['author'] ?? ''));
            $copies = max(1, (int)($body['totalCopies'] ?? 1));
            if ($title === '' || $author === '') {
                jsonResponse(['error' => 'Book title and author are required.'], 400);
            }
            $dupBook = $pdo->prepare("SELECT id FROM books WHERE LOWER(TRIM(title)) = LOWER(?) AND LOWER(TRIM(author)) = LOWER(?) LIMIT 1");
            $dupBook->execute([$title, $author]);
            if ($dupBook->fetch()) {
                jsonResponse(['error' => 'This book already exists in the catalog. Use "+1 Copy" to add stock.'], 409);
            }
            $stmt = $pdo->prepare("INSERT INTO books (title, author, total_copies) VALUES (?, ?, ?)");
            $stmt->execute([$title, $author, $copies]);
            jsonResponse(['ok' => true, 'state' => fetchFullState($pdo)]);
            break;

        case 'add_copy':
            requireAuth();
            $bookId = (int)($body['bookId'] ?? 0);
            $stmt = $pdo->prepare("UPDATE books SET total_copies = total_copies + 1 WHERE id = ?");
            $stmt->execute([$bookId]);
            jsonResponse(['ok' => true, 'state' => fetchFullState($pdo)]);
            break;

        case 'add_student':
            requireAuth();
            $fullName = trim((string)($body['fullName'] ?? ''));
            $classGrade = trim((string)($body['classGrade'] ?? ''));
            if ($fullName === '' || $classGrade === '') {
                jsonResponse(['error' => 'Full name and class/grade are required.'], 400);
            }
            $dupStu = $pdo->prepare("SELECT id FROM students WHERE LOWER(TRIM(full_name)) = LOWER(?) AND LOWER(TRIM(class_grade)) = LOWER(?) LIMIT 1");
            $dupStu->execute([$fullName, $classGrade]);
            if ($dupStu->fetch()) {
                jsonResponse(['error' => 'Duplicate blocked: this student is already registered in this class.'], 409);
            }
            $stmt = $pdo->prepare("INSERT INTO students (full_name, class_grade) VALUES (?, ?)");
            $stmt->execute([$fullName, $classGrade]);
            jsonResponse(['ok' => true, 'state' => fetchFullState($pdo)]);
            break;

        case 'issue_book':
            requireAuth();
            syncExpiredDeadlines($pdo);

            $bookId = (int)($body['bookId'] ?? 0);
            $borrowedDate = (string)($body['borrowedDate'] ?? date('Y-m-d'));
            $expectedReturnDate = (string)($body['expectedReturnDate'] ?? date('Y-m-d', strtotime('+14 days')));

            if ($expectedReturnDate < date('Y-m-d')) {
                jsonResponse(['error' => 'Expected return date cannot be in the past.'], 400);
            }
            if ($expectedReturnDate < $borrowedDate) {
                jsonResponse(['error' => 'Expected return date cannot be earlier than borrowed date.'], 400);
            }

            if (!empty($body['isNewStudent'])) {
                $fullName = trim((string)($body['fullName'] ?? ''));
                $classGrade = trim((string)($body['classGrade'] ?? ''));
                if ($fullName === '' || $classGrade === '') {
                    jsonResponse(['error' => 'Student full name and class/grade are required.'], 400);
                }
                $dupStu = $pdo->prepare("SELECT id FROM students WHERE LOWER(TRIM(full_name)) = LOWER(?) AND LOWER(TRIM(class_grade)) = LOWER(?) LIMIT 1");
                $dupStu->execute([$fullName, $classGrade]);
                if ($dupStu->fetch()) {
                    jsonResponse(['error' => 'This student is already registered in this class. Select them under Existing Student.'], 409);
                }
                $stmt = $pdo->prepare("INSERT INTO students (full_name, class_grade) VALUES (?, ?)");
                $stmt->execute([$fullName, $classGrade]);
                $studentId = (int)$pdo->lastInsertId();
            } else {
                $studentId = (int)($body['studentId'] ?? 0);
            }

            // Server-side enforcement of LabGuard borrowing rules
            $stuStmt = $pdo->prepare("SELECT * FROM students WHERE id = ?");
            $stuStmt->execute([$studentId]);
            $student = $stuStmt->fetch();
            if (!$student) {
                jsonResponse(['error' => 'Student not found.'], 404);
            }

            $dlStmt = $pdo->prepare("SELECT COUNT(*) FROM loans WHERE student_id = ? AND status = 'lost' AND payment_status = 'deadline'");
            $dlStmt->execute([$studentId]);
            if ((int)$dlStmt->fetchColumn() > 0 || (int)$student['manual_blacklist'] === 1) {
                jsonResponse(['error' => 'Blocked: student is blacklisted due to unpaid deadline lost book or librarian decision.'], 403);
            }

            $usedStmt = $pdo->prepare("
                SELECT COUNT(*) FROM loans
                WHERE student_id = ?
                  AND (status = 'in_use' OR (status = 'lost' AND payment_status = 'pending'))
            ");
            $usedStmt->execute([$studentId]);
            $usedSlots = (int)$usedStmt->fetchColumn();
            $maxBooks = (int)$student['max_books'];
            if ($usedSlots >= $maxBooks) {
                jsonResponse(['error' => "Blocked: student already holds {$usedSlots} of {$maxBooks} allowed book(s)."], 403);
            }

            // Prevent borrowing a duplicate copy of the exact same book while already holding it
            $dupLoanStmt = $pdo->prepare("
                SELECT id FROM loans
                WHERE student_id = ? AND book_id = ?
                  AND (status = 'in_use' OR (status = 'lost' AND payment_status IN ('pending', 'deadline')))
                LIMIT 1
            ");
            $dupLoanStmt->execute([$studentId, $bookId]);
            if ($dupLoanStmt->fetch()) {
                jsonResponse(['error' => 'Student already holds an active or unresolved loan for this exact book.'], 409);
            }

            // Check book stock availability
            $bookStmt = $pdo->prepare("SELECT total_copies FROM books WHERE id = ?");
            $bookStmt->execute([$bookId]);
            $totalCopies = $bookStmt->fetchColumn();
            if ($totalCopies === false) {
                jsonResponse(['error' => 'Book not found.'], 404);
            }

            $outStmt = $pdo->prepare("
                SELECT COUNT(*) FROM loans
                WHERE book_id = ?
                  AND (status = 'in_use' OR (status = 'lost' AND payment_status IN ('pending', 'deadline')))
            ");
            $outStmt->execute([$bookId]);
            $outCopies = (int)$outStmt->fetchColumn();
            if ((int)$totalCopies - $outCopies <= 0) {
                jsonResponse(['error' => 'No available copies left for this book.'], 409);
            }

            $ins = $pdo->prepare("
                INSERT INTO loans (student_id, book_id, borrowed_date, expected_return_date, status)
                VALUES (?, ?, ?, ?, 'in_use')
            ");
            $ins->execute([$studentId, $bookId, $borrowedDate, $expectedReturnDate]);
            jsonResponse(['ok' => true, 'state' => fetchFullState($pdo)]);
            break;

        case 'mark_returned':
            requireAuth();
            $loanId = (int)($body['loanId'] ?? 0);
            $stmt = $pdo->prepare("
                UPDATE loans
                SET status = 'returned', returned_date = CURDATE()
                WHERE id = ? AND status = 'in_use'
            ");
            $stmt->execute([$loanId]);
            jsonResponse(['ok' => true, 'state' => fetchFullState($pdo)]);
            break;

        case 'mark_lost':
            requireAuth();
            $loanId = (int)($body['loanId'] ?? 0);
            $deadline = (string)($body['paymentDeadline'] ?? date('Y-m-d', strtotime('+7 days')));
            $paymentStatus = ($body['paymentStatus'] ?? 'pending') === 'deadline' ? 'deadline' : 'pending';
            $note = trim((string)($body['note'] ?? ''));
            if ($paymentStatus === 'pending' && $deadline < date('Y-m-d')) {
                jsonResponse(['error' => 'Payment deadline cannot be in the past for a Pending lost book.'], 400);
            }

            $stmt = $pdo->prepare("
                UPDATE loans
                SET status = 'lost',
                    marked_lost_date = CURDATE(),
                    payment_deadline = ?,
                    payment_status = ?,
                    lost_note = ?
                WHERE id = ? AND status = 'in_use'
            ");
            $stmt->execute([$deadline, $paymentStatus, $note, $loanId]);
            jsonResponse(['ok' => true, 'state' => fetchFullState($pdo)]);
            break;

        case 'mark_paid':
            requireAuth();
            $loanId = (int)($body['loanId'] ?? 0);
            $check = $pdo->prepare("SELECT student_id, payment_status, payment_deadline FROM loans WHERE id = ? AND status = 'lost'");
            $check->execute([$loanId]);
            $loan = $check->fetch();
            if (!$loan) {
                jsonResponse(['error' => 'Lost loan record not found.'], 404);
            }
            $wasLate = ($loan['payment_status'] === 'deadline') || (!empty($loan['payment_deadline']) && $loan['payment_deadline'] < date('Y-m-d'));

            $upd = $pdo->prepare("
                UPDATE loans
                SET payment_status = 'paid',
                    paid_date = CURDATE(),
                    paid_after_deadline = ?
                WHERE id = ?
            ");
            $upd->execute([$wasLate ? 1 : 0, $loanId]);
            jsonResponse([
                'ok'        => true,
                'wasLate'   => $wasLate,
                'studentId' => (string)$loan['student_id'],
                'state'     => fetchFullState($pdo),
            ]);
            break;

        case 'mark_deadline':
            requireAuth();
            $loanId = (int)($body['loanId'] ?? 0);
            $stmt = $pdo->prepare("
                UPDATE loans
                SET payment_status = 'deadline',
                    lost_note = 'Denied to pay or missed deadline — student blacklisted.'
                WHERE id = ? AND status = 'lost'
            ");
            $stmt->execute([$loanId]);
            jsonResponse(['ok' => true, 'state' => fetchFullState($pdo)]);
            break;

        case 'review_student':
            requireAuth();
            $studentId = (int)($body['studentId'] ?? 0);
            $decision = (string)($body['decision'] ?? 'allow_2');
            $note = trim((string)($body['reviewNote'] ?? ''));

            $manualBlacklist = 0;
            $maxBooks = 2;
            if ($decision === 'blacklist') {
                $manualBlacklist = 1;
                $maxBooks = 0;
            } elseif ($decision === 'allow_1') {
                $maxBooks = 1;
            }

            $stmt = $pdo->prepare("
                UPDATE students
                SET max_books = ?, manual_blacklist = ?, review_note = ?
                WHERE id = ?
            ");
            $stmt->execute([$maxBooks, $manualBlacklist, $note, $studentId]);
            jsonResponse(['ok' => true, 'state' => fetchFullState($pdo)]);
            break;

        case 'clear_all_data':
            requireAuth();
            // Wipe all test/default library records while keeping the librarian admin account intact
            $pdo->exec("DELETE FROM loans");
            $pdo->exec("DELETE FROM students");
            $pdo->exec("DELETE FROM books");
            $pdo->exec("ALTER TABLE loans AUTO_INCREMENT = 1");
            $pdo->exec("ALTER TABLE students AUTO_INCREMENT = 1");
            $pdo->exec("ALTER TABLE books AUTO_INCREMENT = 1");
            jsonResponse(['ok' => true, 'state' => fetchFullState($pdo)]);
            break;

        case 'reset_sample_data':
            requireAuth();
            $pdo->exec("DELETE FROM loans");
            $pdo->exec("DELETE FROM students");
            $pdo->exec("DELETE FROM books");
            $pdo->exec("ALTER TABLE loans AUTO_INCREMENT = 1");
            $pdo->exec("ALTER TABLE students AUTO_INCREMENT = 1");
            $pdo->exec("ALTER TABLE books AUTO_INCREMENT = 1");

            $pdo->exec("
                INSERT INTO books (title, author, total_copies) VALUES
                  ('Introduction to Algorithms', 'Thomas H. Cormen', 6),
                  ('Organic Chemistry', 'Paula Yurkanis Bruice', 5),
                  ('Clean Code', 'Robert C. Martin', 4),
                  ('Principles of Economics', 'N. Gregory Mankiw', 5),
                  ('Campbell Biology', 'Lisa A. Urry', 6),
                  ('University Physics', 'Hugh D. Young', 4)
            ");
            $pdo->exec("
                INSERT INTO students (full_name, class_grade, max_books, manual_blacklist, review_note) VALUES
                  ('Amina Ndayisaba', 'Year 2 — Computer Science', 2, 0, ''),
                  ('Daniel Okafor', 'Year 1 — Science', 2, 0, ''),
                  ('Priya Deshmukh', 'Year 3 — Biology', 2, 0, ''),
                  ('Jean-Paul Habimana', 'Year 3 — Economics', 2, 0, ''),
                  ('Grace Wanjiku', 'Year 1 — Physics', 1, 0, 'Paid after deadline — restricted to 1 book starting from review.'),
                  ('Samuel Mensah', 'Year 2 — Computer Science', 2, 0, '')
            ");
            $pdo->exec("
                INSERT INTO loans (student_id, book_id, borrowed_date, expected_return_date, status, returned_date, marked_lost_date, payment_deadline, payment_status, paid_date, paid_after_deadline, lost_note) VALUES
                  (1, 1, DATE_SUB(CURDATE(), INTERVAL 5 DAY), DATE_ADD(CURDATE(), INTERVAL 9 DAY), 'in_use', NULL, NULL, NULL, NULL, NULL, 0, ''),
                  (1, 3, DATE_SUB(CURDATE(), INTERVAL 2 DAY), DATE_ADD(CURDATE(), INTERVAL 12 DAY), 'in_use', NULL, NULL, NULL, NULL, NULL, 0, ''),
                  (2, 2, DATE_SUB(CURDATE(), INTERVAL 6 DAY), DATE_ADD(CURDATE(), INTERVAL 8 DAY), 'in_use', NULL, NULL, NULL, NULL, NULL, 0, ''),
                  (3, 5, DATE_SUB(CURDATE(), INTERVAL 18 DAY), DATE_SUB(CURDATE(), INTERVAL 4 DAY), 'lost', NULL, DATE_SUB(CURDATE(), INTERVAL 2 DAY), DATE_ADD(CURDATE(), INTERVAL 5 DAY), 'pending', NULL, 0, 'Student informed to pay before deadline.'),
                  (4, 4, DATE_SUB(CURDATE(), INTERVAL 30 DAY), DATE_SUB(CURDATE(), INTERVAL 16 DAY), 'lost', NULL, DATE_SUB(CURDATE(), INTERVAL 14 DAY), DATE_SUB(CURDATE(), INTERVAL 3 DAY), 'deadline', NULL, 0, 'Missed payment deadline — blacklisted pending librarian review.'),
                  (5, 6, DATE_SUB(CURDATE(), INTERVAL 40 DAY), DATE_SUB(CURDATE(), INTERVAL 26 DAY), 'lost', NULL, DATE_SUB(CURDATE(), INTERVAL 24 DAY), DATE_SUB(CURDATE(), INTERVAL 15 DAY), 'paid', DATE_SUB(CURDATE(), INTERVAL 10 DAY), 1, 'Paid late; librarian reviewed and allowed 1 book limit.'),
                  (6, 1, DATE_SUB(CURDATE(), INTERVAL 15 DAY), DATE_SUB(CURDATE(), INTERVAL 1 DAY), 'returned', DATE_SUB(CURDATE(), INTERVAL 3 DAY), NULL, NULL, NULL, NULL, 0, '')
            ");
            jsonResponse(['ok' => true, 'state' => fetchFullState($pdo)]);
            break;

        default:
            jsonResponse(['error' => 'Unknown API action.'], 400);
    }
} catch (Throwable $e) {
    jsonResponse(['error' => 'Server error: ' . $e->getMessage()], 500);
}
