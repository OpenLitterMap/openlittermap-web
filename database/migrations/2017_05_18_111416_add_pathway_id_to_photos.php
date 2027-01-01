<?php

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

class AddPathwayIdToPhotos extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('photos', function (Blueprint $table): void {
            $table->integer('pathways_id')->unsigned()->nullable();
            $table->foreign('pathways_id')->references('id')->on('pathways');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('photos', function (Blueprint $table): void {
            $table->dropForeign(['pathways_id']);
            $table->dropColumn('pathways_id');
        });
    }
}
