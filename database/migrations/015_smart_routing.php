<?php
/**
 * 015: smart routing columns (dispatch_mode on rotation_settings, waypoints_json on routes).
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

    if (!$hasCol('rotation_settings', 'dispatch_mode')) {
        $pdo->exec("ALTER TABLE rotation_settings
                    ADD COLUMN dispatch_mode ENUM('fair_rotation','smart_proximity')
                    NOT NULL DEFAULT 'fair_rotation' AFTER auto_assign_enabled");
    }

    if (!$hasCol('routes', 'waypoints_json')) {
        $pdo->exec('ALTER TABLE routes ADD COLUMN waypoints_json TEXT NULL DEFAULT NULL AFTER path_json');
    }
};
