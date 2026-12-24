<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Copia del nombre de campaña y del alias del influencer en el momento del pedido:
     * el historial no cambia si luego se renombra o se elimina la campaña.
     * Las filas existentes se rellenan con los valores actuales.
     */
    public function up(): void
    {
        Schema::table('influencer_order_attributions', function (Blueprint $table) {
            $table->string('campaign_name')->nullable()->after('campaign_id');
            $table->string('influencer_alias')->nullable()->after('influencer_id');
        });

        DB::table('influencer_order_attributions')->orderBy('id')->each(function ($row) {
            DB::table('influencer_order_attributions')->where('id', $row->id)->update([
                'campaign_name' => DB::table('discount_campaigns')->where('id', $row->campaign_id)->value('name'),
                'influencer_alias' => DB::table('influencers')->where('id', $row->influencer_id)->value('alias'),
            ]);
        });
    }

    public function down(): void
    {
        Schema::table('influencer_order_attributions', function (Blueprint $table) {
            $table->dropColumn(['campaign_name', 'influencer_alias']);
        });
    }
};
