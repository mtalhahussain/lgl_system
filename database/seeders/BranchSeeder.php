<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Support\BranchBackfill;
use Illuminate\Database\Seeder;

/**
 * Ensures the institute's first branch (config/branches.php: NIPA) exists and owns
 * every record that has no branch yet. Safe to run on live data: it never deletes,
 * duplicates or moves records, and leaves branches an Admin has edited alone.
 * Live: php artisan db:seed --class=BranchSeeder --force
 */
class BranchSeeder extends Seeder
{
    public function run(): void
    {
        $defaults = BranchBackfill::defaultAttributes();
        $first = Branch::orderBy('id')->first();
        // Earlier builds created the automatic first branch as code MAIN; turn it into the configured branch.
        if ($first && $first->code === 'MAIN' && $defaults['code'] !== 'MAIN'
            && ! Branch::where('code', $defaults['code'])->orWhere('name', $defaults['name'])->exists()) {
            $first->update($defaults);
        }
        // Creates the branch when none exists and maps unowned rows to it.
        BranchBackfill::run();
        $this->command?->info('Default branch: '.Branch::orderBy('id')->value('name'));
    }
}
