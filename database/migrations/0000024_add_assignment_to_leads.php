<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up()
    {
        Schema::table(config('sales-management.tablePrefix').'leads', function (Blueprint $table) {
            $table->unsignedBigInteger('assigned_to')->nullable()->index();
            $table->timestamp('assigned_at')->nullable();
        });
    }

    public function down()
    {
        $tableName = config('sales-management.tablePrefix').'leads';

        Schema::table($tableName, function (Blueprint $table) use ($tableName) {
            $table->dropIndex($tableName.'_assigned_to_index');
            $table->dropColumn(['assigned_to', 'assigned_at']);
        });
    }
};
