<?php
/**
 * 016: link each driver to an operator (drivers.operator_id -> users.id).
 * Safe to run more than once.
 */
declare(strict_types=1);

return static function (PDO $pdo): void {
    $hasCol = static function (string $table, string $col) use ($pdo): bool {
        $st = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?'
        );
        $st->execute([$table, $col]);
        return (int)$st->fetchColumn() > 0;
    };

    if (!$hasCol('drivers', 'operator_id')) {
        $pdo->exec('ALTER TABLE drivers
                    ADD COLUMN operator_id INT UNSIGNED NULL DEFAULT NULL AFTER user_id,
                    ADD KEY idx_drivers_operator (operator_id),
                    ADD CONSTRAINT fk_drivers_operator FOREIGN KEY (operator_id) REFERENCES users (id) ON DELETE SET NULL ON UPDATE CASCADE');
    }
};
