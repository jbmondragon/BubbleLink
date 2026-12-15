<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Exports order data as CSV files for analysis outside the app.
 *
 * Only the columns listed here are exported. Names, emails, phone numbers and
 * addresses are left out, and customers appear only as an id.
 */
class ExportAnalysisData extends Command
{
    private const TABLES = [
        'shops' => ['id', 'shop_name'],
        'services' => ['id', 'name'],
        'shop_services' => ['id', 'shop_id', 'service_id', 'price'],
        'orders' => [
            'id', 'customer_id', 'shop_id', 'shop_service_id', 'service_mode', 'number_of_loads', 'unit_price', 'total_price',
            'status', 'payment_method', 'payment_status', 'shop_rating', 'delivery_datetime', 'created_at',
        ],
        'order_status_history' => ['order_id', 'from_status', 'to_status', 'changed_at'],
    ];

    protected $signature = 'analysis:export {--path=analysis/data : Folder to write the CSV files to}';

    protected $description = 'Export order data as CSV files, without personal details';

    public function handle(): int
    {
        $folder = base_path($this->option('path'));
        File::ensureDirectoryExists($folder);

        foreach (self::TABLES as $table => $columns) {
            $file = fopen("{$folder}/{$table}.csv", 'w');
            fputcsv($file, $columns, escape: '');

            $rows = 0;
            foreach (DB::table($table)->select($columns)->orderBy($table === 'order_status_history' ? 'id' : $columns[0])->cursor() as $row) {
                fputcsv($file, (array) $row, escape: '');
                $rows++;
            }

            fclose($file);
            $this->line("{$table}.csv: {$rows} rows");
        }

        return self::SUCCESS;
    }
}
