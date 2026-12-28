<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('imposition_items', function (Blueprint $table): void {
            $table->decimal('border_mm', 5, 2)->default(0.00)->after('remove_inner_holes');
            $table->string('border_color', 16)->default('#FFFFFF')->after('border_mm');
            $table->string('border_size_mode', 24)->default('keep_size')->after('border_color');
        });
    }

    public function down(): void
    {
        Schema::table('imposition_items', function (Blueprint $table): void {
            $table->dropColumn([
                'border_mm',
                'border_color',
                'border_size_mode',
            ]);
        });
    }
};
