<?php

use App\Models\AppUpdate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('app_updates', 'popup_on_publish')) {
            return;
        }
        if (!Schema::hasTable('app_update_popup_publications')) {
            Schema::create('app_update_popup_publications', function (Blueprint $table) {
                $table->char('content_key', 64)->primary();
                $table->unsignedBigInteger('app_update_id')->nullable()->index();
            });
        }
        // Reserve existing copy in every publication state. A null owner never opens a popup.
        AppUpdate::chunkById(100, function ($updates) {
            $rows = $updates->map(fn (AppUpdate $update) => [
                'content_key' => $update->popupContentKey(), 'app_update_id' => null,
            ])->all();
            DB::table('app_update_popup_publications')->insertOrIgnore($rows);
        });
        // Enable new writers only after the historical identities are committed.
        Schema::table('app_updates', function (Blueprint $table) {
            $table->boolean('popup_on_publish')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('app_updates', function (Blueprint $table) {
            $table->dropColumn('popup_on_publish');
        });
        Schema::dropIfExists('app_update_popup_publications');
    }
};
