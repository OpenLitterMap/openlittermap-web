<?php

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

class AddShowNameusernameLocations extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('show_name_maps')->default(false);
            $table->boolean('show_username_maps')->default(false);
            $table->boolean('show_name_createdby')->default(false);
            $table->boolean('show_username_createdby')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('show_name_maps');
            $table->dropColumn('show_username_maps');
            $table->dropColumn('show_name_createdby');
            $table->dropColumn('show_username_createdby');
        });
    }
}
