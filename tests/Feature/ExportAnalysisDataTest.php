<?php

use Illuminate\Support\Facades\File;

it('exports order data without personal details', function () {
    $this->seed();

    $path = 'storage/framework/testing/analysis';
    $this->artisan('analysis:export', ['--path' => $path])->assertSuccessful();

    $files = collect(File::files(base_path($path)));
    $contents = $files->map(fn ($file) => $file->getContents())->implode("\n");
    File::deleteDirectory(base_path($path));

    expect($files->map->getFilename()->sort()->values()->all())
        ->toBe(['order_status_history.csv', 'orders.csv', 'services.csv', 'shop_services.csv', 'shops.csv']);
    expect($contents)
        ->toContain("Sofia's Bubble")
        ->not->toContain('@')
        ->not->toContain('Bob Customer')
        ->not->toContain('Tacloban');
});
