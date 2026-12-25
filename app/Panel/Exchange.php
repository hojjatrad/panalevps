<?php

declare(strict_types=1);

namespace App\Panel;

use App\Core\Support\Fa;
use App\Core\Support\Jalali;
use App\Exceptions\ShopException;
use App\Vpn\PanelException;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;
use XMLReader;

/** خروجی و ورودی اکسل و JSON برای همه بخش‌ها. ورودی از همان مسیر فرم می‌گذرد، پس مجوز و اعتبارسنجی یکسان است. */
final class Exchange
{
    private const MAX_ROWS = 2000;

    public function __construct(private readonly ResourceManager $manager) {}

    /** @param array<string,mixed> $params همان جستجو و فیلتر صفحه */
    public function export(Resource $resource, array $params, string $format): StreamedResponse
    {
        $name = $resource::key().'-'.Jalali::format(now(), 'Y-m-d');
        $rows = function () use ($resource, $params): iterable {
            for ($page = 1; $page <= 500; $page++) {
                $result = $this->manager->list($resource, [...$params, 'page' => $page], 200);
                yield from $result->items();
                if ($page >= $result->lastPage()) {
                    return;
                }
            }
        };
        if ($format === 'json') {
            return response()->streamDownload(function () use ($resource, $rows): void {
                echo '[';
                $first = true;
                foreach ($rows() as $record) {
                    echo ($first ? '' : ',')."\n".json_encode(['id' => $record->getKey(), ...$this->exportable($resource, $record)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    $first = false;
                }
                echo "\n]";
            }, $name.'.json', ['Content-Type' => 'application/json; charset=utf-8']);
        }

        return response()->streamDownload(function () use ($resource, $rows): void {
            $writer = new Writer;
            $writer->openToFile('php://output');
            $editable = $resource::editable() || $resource::creatable();
            $header = null;
            foreach ($rows() as $record) {
                $cells = $editable ? $this->exportable($resource, $record, true) : $this->columns($resource, $record);
                if ($header === null) {
                    $header = array_keys($cells);
                    $writer->addRow(new Row(array_map(fn (string $h): Cell => new StringCell($h, null), ['شناسه', ...$header]), (new Style)->setFontBold()));
                }
                $writer->addRow(new Row([new NumericCell((int) $record->getKey(), null), ...array_map(self::cell(...), array_values($cells))]));
            }
            if ($header === null) {
                $writer->addRow(new Row([new StringCell('موردی برای خروجی نیست', null)]));
            }
            $writer->close();
        }, $name.'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    /** متنی که با = شروع می‌شود نباید در اکسل به فرمول تبدیل شود؛ نام تلگرام کاربر در اختیار خود اوست. */
    private static function cell(mixed $value): Cell
    {
        return is_int($value) || is_float($value) ? new NumericCell($value, null) : new StringCell(Str::limit((string) $value, 32000, ''), null);
    }

    /**
     * مقدار فیلدهای فرم؛ مقدارهای محرمانه هرگز در خروجی نمی‌آیند.
     *
     * @return array<string,mixed>
     */
    private function exportable(Resource $resource, Model $record, bool $flat = false): array
    {
        $values = $this->manager->values($resource, $record);
        $out = [];
        foreach ($resource->fields($record) as $field) {
            if ($field->type === 'secret' || $field->isVirtual()) {
                continue;
            }
            $value = $values[$field->name] ?? null;
            if ($flat) {
                $value = match (true) {
                    is_bool($value) => $value ? 1 : 0, is_array($value) => array_is_list($value) && array_filter($value, is_array(...)) === [] ? implode(', ', $value) : json_encode($value, JSON_UNESCAPED_UNICODE), default => $value,
                };
            }
            $out[$flat ? $field->label : $field->name] = $value;
        }

        return $out;
    }

    /** @return array<string,mixed> */
    private function columns(Resource $resource, Model $record): array
    {
        $out = [];
        foreach ($resource->columns() as $column) {
            $raw = $column->raw($record);
            $out[$column->label] = $column->type === 'badge' || $raw instanceof DateTimeInterface || is_array($raw) ? $column->cell($record)['t'] : $raw;
        }

        return $out;
    }

    /** @return array{created:int, updated:int, errors:list<array{row:int, message:string}>, total:int} */
    public function import(Resource $resource, string $path, string $extension, bool $dry): array
    {
        $result = ['created' => 0, 'updated' => 0, 'errors' => [], 'total' => 0];
        $byLabel = [];
        foreach ($resource->fields(null) as $field) {
            if (! $field->isVirtual()) {
                $byLabel[$field->label] = $byLabel[$field->name] = $field;
            }
        }
        foreach ($this->read($path, $extension) as $number => $row) {
            if (++$result['total'] > self::MAX_ROWS) {
                $result['errors'][] = ['row' => $number, 'message' => 'هر بار حداکثر '.Fa::number(self::MAX_ROWS).' ردیف خوانده می‌شود.'];
                break;
            }
            $id = (int) ($row['شناسه'] ?? $row['id'] ?? 0) ?: null;
            $input = [];
            foreach ($row as $label => $value) {
                if (isset($byLabel[$label])) {
                    $input[$byLabel[$label]->name] = self::parse($byLabel[$label], $value);
                }
            }
            if ($input === []) {
                $result['errors'][] = ['row' => $number, 'message' => 'هیچ ستونی با نام فیلدهای این بخش یکی نیست.'];

                continue;
            }
            try {
                // ستون‌هایی که در فایل نیامده‌اند مقدار فعلی رکورد را نگه می‌دارند
                $all = $id !== null ? [...$this->manager->values($resource, $this->manager->find($resource, $id)), ...$input] : $input;
                $dry ? $this->manager->prepare($resource, $id, $all) : $this->manager->save($resource, $id, $all);
                $result[$id !== null ? 'updated' : 'created']++;
            } catch (ValidationException $e) {
                $result['errors'][] = ['row' => $number, 'message' => (string) collect($e->errors())->flatten()->first()];
            } catch (ModelNotFoundException) {
                $result['errors'][] = ['row' => $number, 'message' => 'موردی با این شناسه پیدا نشد.'];
            } catch (ShopException|PanelException|AuthorizationException $e) {
                $result['errors'][] = ['row' => $number, 'message' => $e->getMessage()];
            }
        }
        $result['errors'] = array_slice($result['errors'], 0, 100);

        return $result;
    }

    private static function parse(Field $field, mixed $value): mixed
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }
        if (! is_string($value)) {
            return $field->type === 'toggle' ? (bool) $value : $value;
        }
        $value = trim($value);

        return match ($field->type) {
            'toggle' => in_array(mb_strtolower(Fa::en($value)), ['1', 'true', 'yes', 'بله', 'روشن', 'فعال'], true),
            'date' => $value === '' ? null : (Jalali::parse($value)?->toIso8601String() ?? $value),
            'multi', 'tags' => $value === '' ? [] : array_map(trim(...), preg_split('/[,،]/u', $value) ?: []),
            'repeater', 'keyvalue' => $value === '' ? [] : json_decode($value, true),
            default => $value,
        };
    }

    /** @return iterable<int, array<string,mixed>> شماره ردیف => ستون‌ها */
    private function read(string $path, string $extension): iterable
    {
        if ($extension === 'json') {
            $data = json_decode((string) file_get_contents($path), true);
            if (! is_array($data) || ! array_is_list($data)) {
                throw new ShopException('فایل JSON باید فهرستی از موردها باشد.');
            }
            foreach ($data as $i => $row) {
                if (is_array($row)) {
                    yield $i + 1 => $row;
                }
            }

            return;
        }
        if ($extension === 'xlsx' && ! class_exists(XMLReader::class)) {
            throw new ShopException('افزونه xmlreader روی این هاست فعال نیست. فایل را به شکل CSV یا JSON ذخیره کنید.');
        }
        $reader = $extension === 'xlsx' ? new XlsxReader : new CsvReader;
        $reader->open($path);
        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $header = null;
                foreach ($sheet->getRowIterator() as $number => $row) {
                    $cells = $row->toArray();
                    if ($header === null) {
                        $header = array_map(fn ($h): string => trim(is_scalar($h) ? (string) $h : '', " \t\n\r\0\x0B\u{FEFF}"), $cells);

                        continue;
                    }
                    if (array_filter($cells, fn ($v): bool => $v !== '' && $v !== null) === []) {
                        continue;
                    }
                    $line = [];
                    foreach ($header as $i => $label) {
                        if ($label !== '' && array_key_exists($i, $cells)) {
                            $line[$label] = $cells[$i];
                        }
                    }
                    yield $number => $line;
                }
                break; // فقط برگه اول
            }
        } finally {
            $reader->close();
        }
    }
}
