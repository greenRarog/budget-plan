<?php

namespace App\Pdf;

use Dompdf\Dompdf;
use Dompdf\Options;
use RuntimeException;
use Throwable;

/**
 * Превращает готовую разметку в PDF в памяти.
 *
 * Библиотеке закрыто всё, что ей не нужно: сеть, чтение файлов по ссылкам из разметки, сценарии.
 * Свои служебные файлы (части шрифта, сведения о шрифте) она пишет только в отдельный каталог
 * этого вызова, и каталог удаляется при любом исходе. Самого PDF на диске не бывает.
 *
 * Три рубежа уборки: обычное завершение и ошибка — сразу; аварийная остановка PHP (кончилась
 * память, вышло время) — при завершении запроса; внезапно убитый процесс — следующим же PDF.
 */
final class PdfRenderer
{
    public const string FONT = 'DejaVu Sans';

    /** Длинный лист занимает много памяти: на предельных 500 строках замерено около 330 МБ. */
    private const string MEMORY_LIMIT = '512M';

    private const string FOLDER_PREFIX = 'bp-pdf-';

    /** Каталог старше этого срока считается брошенным: сборка длится секунды. */
    public const int STALE_AFTER_SECONDS = 900;

    /** @var array<string, true> каталоги, которые ещё не убраны */
    private static array $live = [];

    /** Запас памяти: освобождается при аварийной остановке, чтобы уборке хватило места. */
    private static ?string $reserve = null;

    /**
     * @param 'portrait'|'landscape' $orientation
     * @param string $footer подпись внизу каждой страницы, перед номером страницы
     */
    public function render(string $html, string $title, string $orientation, string $footer): string
    {
        // Предел памяти поднимается только для этого запроса: следующий запрос начнётся с обычным.
        $limit = ini_get('memory_limit');
        if ($limit !== false && $limit !== '-1' && self::bytes($limit) < self::bytes(self::MEMORY_LIMIT)) {
            ini_set('memory_limit', self::MEMORY_LIMIT);
        }

        return self::withPrivateFolder(static function (string $temp) use ($html, $title, $orientation, $footer): string {
            $dompdf = new Dompdf(self::options($temp));
            $dompdf->setPaper('a4', $orientation);
            $dompdf->loadHtml($html, 'UTF-8');
            $dompdf->render();

            $canvas = $dompdf->getCanvas();
            $font = $dompdf->getFontMetrics()->getFont(self::FONT, 'normal');
            $text = ($footer === '' ? '' : $footer . ' · ') . 'стр. {PAGE_NUM} из {PAGE_COUNT}';
            // Подпись стоит у левого поля: длина текста с подставленными номерами заранее неизвестна.
            $canvas->page_text(34, $canvas->get_height() - 30, $text, $font, 7, [0.3, 0.3, 0.3]);
            // В свойствах файла только общее название: ни почты, ни имён.
            $dompdf->addInfo('Title', $title);

            return (string) $dompdf->output();
        });
    }

    /**
     * Выполняет работу с отдельным каталогом для служебных файлов и удаляет его при любом исходе,
     * в том числе при ошибке посреди сборки.
     *
     * @template T
     * @param callable(string): T $work
     * @return T
     */
    public static function withPrivateFolder(callable $work): mixed
    {
        self::removeAbandoned();
        if (self::$reserve === null) {
            self::$reserve = str_repeat('x', 64 * 1024);
            // Аварийная остановка обходит finally, но не этот вызов.
            register_shutdown_function(static function (): void {
                self::$reserve = '';
                foreach (array_keys(self::$live) as $path) {
                    self::remove($path);
                }
            });
        }

        $temp = self::makeTemp();
        self::$live[$temp] = true;
        try {
            return $work($temp);
        } finally {
            self::remove($temp);
            unset(self::$live[$temp]);
        }
    }

    /** Убирает каталоги, оставшиеся от внезапно убитых процессов. Чужую идущую сборку не трогает. */
    private static function removeAbandoned(): void
    {
        $deadline = time() - self::STALE_AFTER_SECONDS;
        foreach (glob(rtrim(sys_get_temp_dir(), '/') . '/' . self::FOLDER_PREFIX . '*', GLOB_ONLYDIR) ?: [] as $path) {
            $changed = @filemtime($path);
            if ($changed !== false && $changed < $deadline) {
                self::remove($path);
            }
        }
    }

    private static function options(string $temp): Options
    {
        $options = new Options();
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        // Разметке разрешён только пустой каталог этого вызова.
        $options->setChroot([$temp]);
        $options->setTempDir($temp);
        $options->setFontCache($temp);
        $options->setLogOutputFile('');
        $options->setDefaultFont(self::FONT);
        $options->setDefaultPaperSize('a4');

        return $options;
    }

    private static function makeTemp(): string
    {
        $path = rtrim(sys_get_temp_dir(), '/') . '/' . self::FOLDER_PREFIX . bin2hex(random_bytes(12));
        if (!@mkdir($path, 0700) && !is_dir($path)) {
            throw new RuntimeException('Не удалось создать временный каталог для PDF.');
        }

        return $path;
    }

    private static function remove(string $path): void
    {
        try {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    @unlink($path . '/' . $entry);
                }
            }
            @rmdir($path);
        } catch (Throwable) {
            // Уборка не должна прятать исходную ошибку.
        }
    }

    private static function bytes(string $value): int
    {
        $number = (int) $value;

        return match (strtolower(substr(trim($value), -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }
}
