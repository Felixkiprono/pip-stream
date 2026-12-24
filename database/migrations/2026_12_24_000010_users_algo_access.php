<?php

use App\Pipstream\Algorithm;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * users.algo_access: may run the trading algorithm ("Bank half, protect the rest"). While it is being
 * tested only the owner's accounts have it; the superadmin always does, and gives it to others in
 * Admin. Everyone else who had turned it on goes back to plain copying (open trades are not touched).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->boolean('algo_access')->default(false);
        });
        DB::table('users')->whereIn(DB::raw('lower(email)'), config('pipstream.algorithm_emails'))->update(['algo_access' => true]);
        $without = DB::table('users')->where('algo_access', false)->where('role', '<>', 'superadmin')->pluck('id');
        foreach ($without as $id) {
            Algorithm::stop($id);
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn('algo_access');
        });
    }
};
