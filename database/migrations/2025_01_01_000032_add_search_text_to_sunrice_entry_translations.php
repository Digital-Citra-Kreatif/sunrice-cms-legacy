<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Sunrice\Models\EntryTranslation;

return new class extends Migration
{
    /**
     * Field values as plain text for site search (EntryTranslation::searchText):
     * searching the raw JSON matched field handles and HTML markup.
     */
    public function up(): void
    {
        Schema::table('sunrice_entry_translations', function (Blueprint $table): void {
            $table->longText('search_text')->nullable();
        });
        DB::table('sunrice_entry_translations')->select(['id', 'data'])->orderBy('id')->chunkById(200, function ($rows): void {
            foreach ($rows as $row) {
                $data = json_decode((string) $row->data, true);
                DB::table('sunrice_entry_translations')->where('id', $row->id)
                    ->update(['search_text' => EntryTranslation::searchText(is_array($data) ? $data : [])]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('sunrice_entry_translations', function (Blueprint $table): void {
            $table->dropColumn('search_text');
        });
    }
};
