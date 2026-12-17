<?php // tests/Support/AppLayout.php
namespace App\Tests\Support;

/** One source of truth for where the app's migrations live. During the
 *  feature-folder reorg and after it, tests migrate the app directory plus
 *  every feature directory as one ledger, exactly like bin/kip. */
final class AppLayout
{
    /** @return list<string> */
    public static function migrations(): array
    {
        $root = dirname(__DIR__, 2) . '/app';
        $dirs = [$root . '/migrations'];
        $features = $root . '/Features';
        if (!is_dir($features)) return $dirs; // no scandir warning before the first move
        foreach (scandir($features) ?: [] as $entry) {
            if ($entry[0] === '.') continue;
            $m = $features . '/' . $entry . '/migrations';
            if (is_dir($m)) $dirs[] = $m;
        }
        return $dirs;
    }

    /** A scratch directory holding copies of every migration (app and feature
     *  folders) numbered <= $max, so a test can build the schema as it stood at
     *  that migration. Caller owns the directory (see removeDir()).
     *  @return string */
    public static function migrationsUpTo(int $max): string
    {
        $dir = sys_get_temp_dir() . '/kiption-mig-' . bin2hex(random_bytes(6));
        mkdir($dir, 0777, true);
        foreach (self::migrations() as $src) {
            foreach (scandir($src) ?: [] as $f) {
                if ($f[0] === '.' || !preg_match('/^(\d+)_/', $f, $m) || (int) $m[1] > $max) continue;
                copy($src . '/' . $f, $dir . '/' . $f);
            }
        }
        return $dir;
    }

    public static function removeDir(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $f) @unlink($f);
        @rmdir($dir);
    }
}
