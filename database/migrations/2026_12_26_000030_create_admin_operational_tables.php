<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void {
  Schema::create('user_account_statuses',function(Blueprint $t):void{
   $t->foreignId('user_id')->primary()->constrained('users')->cascadeOnDelete();$t->string('status',20)->default('active');$t->string('reason',500)->nullable();
   $t->timestamp('suspended_at')->nullable();$t->foreignId('suspended_by_user_id')->nullable()->constrained('users')->nullOnDelete();$t->timestamps();$t->index(['status','suspended_at']);
  });
  Schema::create('admin_announcements',function(Blueprint $t):void{
   $t->uuid('id')->primary();$t->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
   $t->foreignId('created_by_membership_id')->nullable()->constrained('admin_memberships')->nullOnDelete();
   $t->string('title',160);$t->text('body');$t->string('category',20)->default('info');$t->string('status',16)->default('published');
   $t->timestamp('published_at')->nullable();$t->timestamp('deleted_at')->nullable();$t->timestamps();$t->index(['status','published_at']);$t->index(['user_id','status','published_at']);
  });
  Schema::create('admin_announcement_reads',function(Blueprint $t):void{
   $t->id();$t->uuid('announcement_id')->constrained('admin_announcements')->cascadeOnDelete();$t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
   $t->timestamp('read_at');$t->timestamps();$t->unique(['announcement_id','user_id'],'admin_announcement_reads_unique');
  });
  Schema::create('admin_runtime_settings',function(Blueprint $t):void{
   $t->string('setting_key',80)->primary();$t->text('setting_value');$t->foreignId('updated_by_membership_id')->nullable()->constrained('admin_memberships')->nullOnDelete();$t->timestamps();
  });
 }
 public function down():void{
  Schema::dropIfExists('admin_runtime_settings');Schema::dropIfExists('admin_announcement_reads');Schema::dropIfExists('admin_announcements');Schema::dropIfExists('user_account_statuses');
 }
};
