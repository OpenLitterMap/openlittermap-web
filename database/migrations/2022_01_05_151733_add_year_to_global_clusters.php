<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddYearToGlobalClusters extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('clusters', function (Blueprint $table): void {
            $table->year('year')->nullable()->index();

            $table->index(['year', 'zoom']);
        });

        Schema::table('photos', function (Blueprint $table): void {
            $table->index('datetime');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('clusters', function (Blueprint $table): void {
            $table->dropColumn('year');
        });
    }
}
