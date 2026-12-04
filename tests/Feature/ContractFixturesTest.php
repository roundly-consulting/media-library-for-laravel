<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\MediaLibrary\DataTransferObjects\RgbaImage;
use RoundlyConsulting\MediaLibrary\Placeholders\BlurHashEncoder;
use RoundlyConsulting\MediaLibrary\Placeholders\ThumbHashEncoder;
use RoundlyConsulting\MediaLibrary\Support\FileNames;

/*
 * The contract fixtures the Rust twin (media-library-for-rust-laravel) copies byte-identical:
 * the package tables' SQLite schema, the ThumbHash/BlurHash encodings of fixed pixels and the
 * file-name rules. Run with MEDIA_WRITE_CONTRACT=1 to rewrite them.
 */

function mediaContract(string $name, string $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('MEDIA_WRITE_CONTRACT') === '1') {
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/** @param array<mixed> $value */
function mediaContractJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
}

/** A deterministic RGBA image: a diagonal gradient with a fading alpha when asked. */
function mediaContractImage(int $width, int $height, bool $alpha): RgbaImage
{
    $pixels = [];

    for ($y = 0; $y < $height; $y++) {
        for ($x = 0; $x < $width; $x++) {
            $pixels[] = intdiv(255 * $x, max(1, $width - 1));
            $pixels[] = intdiv(255 * $y, max(1, $height - 1));
            $pixels[] = intdiv(255 * ($x + $y), max(1, $width + $height - 2));
            $pixels[] = $alpha ? 255 - intdiv(200 * $x, max(1, $width - 1)) : 255;
        }
    }

    return new RgbaImage($width, $height, $pixels);
}

it('matches the schema contract fixture', function (): void {
    // The fixture is the SQLite schema the Rust twin compares against; other engines report it differently.
    if (DB::connection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('The schema fixture is the SQLite dump.');
    }

    $tables = [];

    foreach (['media', 'media_uploads'] as $table) {
        $indexes = array_map(static fn (array $index): array => [
            'name' => $index['name'],
            'columns' => $index['columns'],
            'unique' => (bool) $index['unique'],
            'primary' => (bool) $index['primary'],
        ], Schema::getIndexes($table));
        usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        $foreignKeys = array_map(static fn (array $key): array => [
            'columns' => $key['columns'],
            'foreign_table' => $key['foreign_table'],
            'foreign_columns' => $key['foreign_columns'],
            'on_update' => strtolower((string) $key['on_update']),
            'on_delete' => strtolower((string) $key['on_delete']),
        ], Schema::getForeignKeys($table));
        usort($foreignKeys, static fn (array $a, array $b): int => strcmp(implode(',', $a['columns']), implode(',', $b['columns'])));

        $tables[$table] = [
            'columns' => array_map(static fn (array $column): array => [
                'name' => $column['name'],
                'type' => strtolower((string) $column['type']),
                'nullable' => (bool) $column['nullable'],
                'default' => $column['default'],
                'auto_increment' => (bool) $column['auto_increment'],
            ], Schema::getColumns($table)),
            'indexes' => $indexes,
            'foreign_keys' => $foreignKeys,
        ];
    }

    mediaContract('schema.sqlite.json', mediaContractJson($tables));
});

it('matches the placeholders contract fixture', function (): void {
    $thumbHash = new ThumbHashEncoder;
    $blurHash = new BlurHashEncoder;
    $vectors = [];

    foreach ([[8, 8, false], [16, 9, false], [9, 16, true], [32, 24, true]] as [$width, $height, $alpha]) {
        $image = mediaContractImage($width, $height, $alpha);
        $thumb = $thumbHash->encode($image);
        $blur = $blurHash->encode($image);
        $decoded = $thumbHash->decodeToRgba($thumb);

        $vectors[] = [
            'width' => $width,
            'height' => $height,
            'alpha' => $alpha,
            'thumbhash' => $thumb,
            'blurhash' => $blur,
            'blurhash_3x3' => $blurHash->encode($image, 3, 3),
            'thumbhash_decoded' => ['width' => $decoded->width, 'height' => $decoded->height, 'sha256' => hash('sha256', pack('C*', ...$decoded->pixels))],
            'blurhash_decoded_8x6' => hash('sha256', pack('C*', ...$blurHash->decodeToRgba($blur, 8, 6)->pixels)),
        ];
    }

    mediaContract('placeholders.json', mediaContractJson([
        'image' => 'pixel (x, y) = [255x/(w-1), 255y/(h-1), 255(x+y)/(w+h-2), alpha ? 255-200x/(w-1) : 255], integer division',
        'vectors' => $vectors,
    ]));
});

it('matches the file-names contract fixture', function (): void {
    $names = [
        'photo.jpg', 'Photo Final (1).JPEG', '../../etc/passwd', 'dir\\sub\\file.png', '.htaccess', 'shell.php',
        'shell.php.jpg', 'page.html', 'image.svg', 'archive.tar.gz', 'noext', '', '...', 'ünïcödé.png',
        'a'.str_repeat('b', 250).'.txt', 'null'."\0".'byte.png', 'trailing.', 'x.PHTML', 'script.js', 'notes.txt',
    ];
    $mimes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'application/pdf', 'text/plain', 'text/html', 'image/svg+xml', 'application/octet-stream', null];

    $sanitize = [];
    $extension = [];
    $display = [];

    foreach ($names as $name) {
        $sanitize[] = ['in' => $name, 'out' => FileNames::sanitize($name)];
        $extension[] = ['in' => $name, 'out' => FileNames::extensionOf($name)];
        $display[] = ['in' => $name, 'out' => FileNames::displayName($name)];
    }

    $conform = [];

    foreach (['photo.jpg', 'photo.png', 'photo', 'shell.php', 'doc.PDF', 'page.html', 'x.jpeg'] as $name) {
        foreach ($mimes as $mime) {
            $conform[] = ['name' => $name, 'mime' => $mime, 'out' => FileNames::conform($name, $mime)];
        }
    }

    mediaContract('file-names.json', mediaContractJson([
        'sanitize' => $sanitize,
        'extension_of' => $extension,
        'display_name' => $display,
        'conform' => $conform,
    ]));
});
