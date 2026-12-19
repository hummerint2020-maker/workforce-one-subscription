<?php

namespace WfoHq\Platform\Migrations;

/**
 * Finds the migration files in a folder: NNNN_snake_name.php, numbered 0001, 0002 … with no gaps.
 * Pure: reads file names only. Dotfiles and files that do not end in .php (.DS_Store, editor backups) are skipped;
 * any other .php file, a gap or a duplicate number is refused.
 */
final class MigrationFiles
{
    private const PATTERN = '/^(\d{4})_[a-z0-9_]+\.php$/';

    /**
     * @param list<string> $names file names (not paths)
     * @return array<int, string> number => file name, in order
     */
    public static function fromNames(array $names): array
    {
        $files = [];
        foreach ($names as $name) {
            if ($name === '' || $name[0] === '.' || !str_ends_with($name, '.php') || $name === 'index.php') {
                continue;
            }
            if (!preg_match(self::PATTERN, $name, $m)) {
                throw new \UnexpectedValueException('Not a migration file name: ' . $name);
            }
            $number = (int) $m[1];
            if ($number < 1) {
                throw new \UnexpectedValueException('Migrations start at 0001: ' . $name);
            }
            if (isset($files[$number])) {
                throw new \UnexpectedValueException('Two migrations numbered ' . $m[1] . ': ' . $files[$number] . ', ' . $name);
            }
            $files[$number] = $name;
        }
        ksort($files);
        $expected = 1;
        foreach (array_keys($files) as $number) {
            if ($number !== $expected) {
                throw new \UnexpectedValueException(sprintf('Migration %04d is missing.', $expected));
            }
            $expected++;
        }
        return $files;
    }

    /** @return array<int, string> number => absolute path, in order */
    public static function inFolder(string $dir): array
    {
        $names = scandir($dir);
        if ($names === false) {
            throw new \UnexpectedValueException('Cannot read the migrations folder: ' . $dir);
        }
        $paths = [];
        foreach (self::fromNames(array_values($names)) as $number => $name) {
            $paths[$number] = rtrim($dir, '/') . '/' . $name;
        }
        return $paths;
    }
}
