<?php
/** Find or create a course section owned by the signed-in faculty adviser. */
function resolveAdviserSection(PDO $pdo, int $userId, string $subjectName, string $sectionCode): int {
    $subjectName = trim($subjectName);
    $sectionCode = trim($sectionCode);
    $characterCount = static function (string $value): int {
        $count = preg_match_all('/./us', $value);
        return $count === false ? strlen($value) : $count;
    };

    if ($subjectName === '' || $characterCount($subjectName) > 150) {
        throw new InvalidArgumentException('Enter a subject code or name of 150 characters or fewer.');
    }
    if ($sectionCode === '' || $characterCount($sectionCode) > 30) {
        throw new InvalidArgumentException('Enter a section letter of 30 characters or fewer.');
    }

    $facultyStmt = $pdo->prepare(
        'SELECT fac_id_no, prog_id, is_class_adviser, is_technical_adviser
         FROM faculty WHERE user_id = ?'
    );
    $facultyStmt->execute([$userId]);
    $faculty = $facultyStmt->fetch();
    if (!$faculty || empty($faculty['prog_id']) ||
        (!filter_var($faculty['is_class_adviser'], FILTER_VALIDATE_BOOLEAN) &&
         !filter_var($faculty['is_technical_adviser'], FILTER_VALIDATE_BOOLEAN))) {
        throw new RuntimeException('Only an assigned adviser can create a section this way.');
    }

    $pdo->beginTransaction();
    try {
        // Serialize matching typed entries so concurrent requests do not create
        // duplicate course rows for the same program and subject.
        $lockKey = 'srams-course:' . $faculty['prog_id'] . ':' . strtolower($subjectName);
        $pdo->prepare('SELECT pg_advisory_xact_lock(hashtext(?))')->execute([$lockKey]);

        $courseStmt = $pdo->prepare(
            'SELECT course_id FROM course
             WHERE prog_id = ? AND LOWER(BTRIM(course_name)) = LOWER(?)
             ORDER BY course_id LIMIT 1'
        );
        $courseStmt->execute([$faculty['prog_id'], $subjectName]);
        $courseId = $courseStmt->fetchColumn();
        if ($courseId === false) {
            $createCourse = $pdo->prepare(
                'INSERT INTO course (course_name, prog_id) VALUES (?, ?) RETURNING course_id'
            );
            $createCourse->execute([$subjectName, $faculty['prog_id']]);
            $courseId = $createCourse->fetchColumn();
        }

        $sectionStmt = $pdo->prepare(
            'SELECT sec_id FROM section
             WHERE course_id = ? AND CA_id_no = ? AND LOWER(BTRIM(sec_code)) = LOWER(?)
             ORDER BY sec_id LIMIT 1'
        );
        $sectionStmt->execute([$courseId, $faculty['fac_id_no'], $sectionCode]);
        $sectionId = $sectionStmt->fetchColumn();
        if ($sectionId === false) {
            $createSection = $pdo->prepare(
                'INSERT INTO section (sec_code, CA_id_no, course_id)
                 VALUES (?, ?, ?) RETURNING sec_id'
            );
            $createSection->execute([$sectionCode, $faculty['fac_id_no'], $courseId]);
            $sectionId = $createSection->fetchColumn();
        }

        $pdo->commit();
        return (int) $sectionId;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
