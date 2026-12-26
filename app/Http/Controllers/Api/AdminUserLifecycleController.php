<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;use App\Jobs\DeletePrivateObjectJob;use App\Models\User;use App\Models\UserEntitlement;use App\Services\Entitlements\SubscriptionEventLedger;use App\Services\Storage\PrivateMediaMigrationJournal;
use Illuminate\Http\JsonResponse;use Illuminate\Http\Request;use Illuminate\Support\Facades\DB;use Illuminate\Support\Facades\Schema;use Illuminate\Support\Str;
final class AdminUserLifecycleController extends Controller {
 public function __construct(private readonly PrivateMediaMigrationJournal $journal){}
 public function show(int $id):JsonResponse{
  $u=User::query()->findOrFail($id);$m=DB::table('admin_memberships')->where('user_id',$u->id)->first();$s=DB::table('user_account_statuses')->where('user_id',$u->id)->first();
  $ent=$u->entitlements()->orderBy('code')->get(['code','starts_at','expires_at','revoked_at','revision','source'])->map(static function(UserEntitlement $e):array{
   $now=now();return ['code'=>$e->code,'active'=>$e->revoked_at===null&&$e->starts_at!==null&&$e->starts_at->lte($now)&&($e->expires_at===null||$e->expires_at->gt($now)),'starts_at'=>$e->starts_at?->toISOString(),'expires_at'=>$e->expires_at?->toISOString(),'revoked_at'=>$e->revoked_at?->toISOString(),'revision'=>(int)$e->revision,'source'=>$e->source];
  })->values();
  $w=DB::table('user_wallets')->where('user_id',$u->id)->first(['currency','balance_cents','spendable_cents','status','frozen']);
  return response()->json(['success'=>true,'data'=>['id'=>(string)$u->id,'name'=>$u->name,'email'=>$u->email,'username'=>$u->username,'provider'=>$u->provider??'email','is_guest'=>(bool)$u->is_guest,'is_verified'=>(bool)($u->is_verified||$u->email_verified_at!==null),'joined_at'=>$u->created_at?->toISOString(),
   'last_seen_at'=>DB::table('user_devices')->where('user_id',$u->id)->max('last_seen_at'),'devices_count'=>DB::table('user_devices')->where('user_id',$u->id)->count(),'push_subscriptions_count'=>DB::table('user_push_subscriptions')->where('user_id',$u->id)->count(),
   'account_status'=>$s->status??'active','suspension_reason'=>$s->reason??null,'suspended_at'=>$s->suspended_at??null,'is_admin'=>$m!==null,'admin_role'=>$m->role??null,'entitlements'=>$ent,
   'wallet'=>['currency'=>$w->currency??'USD','balance_cents'=>(int)($w->balance_cents??0),'spendable_cents'=>(int)($w->spendable_cents??0),'status'=>$w->status??'not_created','frozen'=>(bool)($w->frozen??false)]]])->header('Cache-Control','no-store');
 }
 public function suspend(Request $r,int $id):JsonResponse{
  $d=$r->validate(['reason'=>['nullable','string','max:500']]);
  $out=DB::transaction(function()use($r,$id,$d):array{$u=User::query()->whereKey($id)->lockForUpdate()->firstOrFail();if($this->isAdmin($u))return ['error'=>'admin'];
   $actor=$r->attributes->get('raven23_admin_user');$m=$r->attributes->get('raven23_admin_membership');$now=now();$values=['status'=>'suspended','reason'=>trim((string)($d['reason']??''))?:'Suspended by administrator.','suspended_at'=>$now,'suspended_by_user_id'=>$actor->id,'updated_at'=>$now];
   if(DB::table('user_account_statuses')->where('user_id',$u->id)->exists())DB::table('user_account_statuses')->where('user_id',$u->id)->update($values);else DB::table('user_account_statuses')->insert(['user_id'=>$u->id,...$values,'created_at'=>$now]);
   $revoked=$u->tokens()->count();$u->tokens()->delete();$this->audit($r,(int)$m->id,'admin.user.suspended',['user_id'=>(int)$u->id,'revoked_sanctum_sessions'=>$revoked]);return ['account_status'=>'suspended','revoked_sessions'=>$revoked];});
  return ($out['error']??null)==='admin'?response()->json(['success'=>false,'message'=>'Administrator accounts cannot be suspended here.'],409):response()->json(['success'=>true,'data'=>$out]);
 }
 public function restore(Request $r,int $id):JsonResponse{$u=User::query()->findOrFail($id);$m=$r->attributes->get('raven23_admin_membership');DB::table('user_account_statuses')->where('user_id',$u->id)->update(['status'=>'active','reason'=>null,'suspended_at'=>null,'suspended_by_user_id'=>null,'updated_at'=>now()]);$this->audit($r,(int)$m->id,'admin.user.restored',['user_id'=>(int)$u->id]);return response()->json(['success'=>true,'data'=>['account_status'=>'active']]);}
 public function revokeSessions(Request $r,int $id):JsonResponse{$u=User::query()->findOrFail($id);if($this->isAdmin($u))return response()->json(['success'=>false,'message'=>'Use administrator management for admin sessions.'],409);$m=$r->attributes->get('raven23_admin_membership');$n=$u->tokens()->count();$u->tokens()->delete();$this->audit($r,(int)$m->id,'admin.user.sessions_revoked',['user_id'=>(int)$u->id,'revoked_sanctum_sessions'=>$n]);return response()->json(['success'=>true,'data'=>['revoked_sessions'=>$n]]);}
 public function entitlement(Request $r,int $id,SubscriptionEventLedger $ledger):JsonResponse{
  $d=$r->validate(['action'=>['required','in:grant,revoke'],'days'=>['required_if:action,grant','integer','min:1','max:3650']]);$u=User::query()->findOrFail($id);if($this->isAdmin($u))return response()->json(['success'=>false,'message'=>'Administrator accounts cannot receive user entitlements.'],409);
  $m=$r->attributes->get('raven23_admin_membership');$now=now('UTC');$current=$u->entitlements()->where('code','ad_free')->first();
  if($d['action']==='revoke'){if(!$current||$current->revoked_at!==null||($current->expires_at!==null&&$current->expires_at->lte($now)))return response()->json(['success'=>false,'message'=>'No active ad-free entitlement to revoke.'],409);
   $event=$ledger->record($u,'revoked','ad_free','administrative','admin-revoke-'.$u->id.'-'.Str::uuid(),$now,null,null,'admin-membership:'.$m->id,'admin_revoked');
  }else{$until=$now->copy()->addDays((int)$d['days']);$event=$ledger->record($u,'granted','ad_free','administrative','admin-grant-'.$u->id.'-'.Str::uuid(),$now,$now,$until,'admin-membership:'.$m->id,'admin_grant');}
  $this->audit($r,(int)$m->id,'admin.user.entitlement_'.$d['action'],['user_id'=>(int)$u->id,'event_id'=>(int)$event->id,'days'=>$d['days']??null]);
  return response()->json(['success'=>true,'data'=>['event_id'=>(string)$event->id,'event_type'=>$event->event_type,'entitlement'=>'ad_free','projection_status'=>$event->projection_status]]);
 }
 public function destroy(Request $r,int $id):JsonResponse{
  $d=$r->validate(['confirm_email'=>['required','email:rfc','max:190'],'acknowledge_wallet_credit'=>['sometimes','boolean']]);$m=$r->attributes->get('raven23_admin_membership');$email=Str::lower(trim($d['confirm_email']));
  $out=DB::transaction(function()use($r,$id,$d,$m,$email):array{$u=User::query()->whereKey($id)->lockForUpdate()->firstOrFail();if(Str::lower($u->email)!==$email)return ['error'=>'email'];if($this->isAdmin($u))return ['error'=>'admin'];
   $w=DB::table('user_wallets')->where('user_id',$u->id)->lockForUpdate()->first();$balance=(int)($w->balance_cents??0);if($balance>0&&!($d['acknowledge_wallet_credit']??false))return ['error'=>'wallet','balance'=>$balance];
   if(Schema::hasTable('user_media'))foreach($u->media()->orderBy('id')->get() as $media){$this->journal->lockAndGetRevision();$this->journal->recordDelete($media,'account_delete');DeletePrivateObjectJob::dispatch((string)$media->object_key)->afterCommit();}
   $u->tokens()->delete();DB::table('email_verification_tokens')->where('user_id',$u->id)->delete();$reset=(string)config('auth.passwords.users.table','password_reset_tokens');if(Schema::hasTable($reset))DB::table($reset)->where('email',$u->email)->delete();
   $this->audit($r,(int)$m->id,'admin.user.deleted',['user_id'=>(int)$u->id,'wallet_balance_cents'=>$balance,'wallet_credit_acknowledged'=>(bool)($d['acknowledge_wallet_credit']??false)]);$u->delete();return ['deleted'=>true,'wallet_balance_cents'=>$balance];});
  return match($out['error']??null){'email'=>response()->json(['success'=>false,'message'=>'Confirmation email does not match.'],422),'admin'=>response()->json(['success'=>false,'message'=>'Administrator/owner accounts are protected from deletion.'],409),'wallet'=>response()->json(['success'=>false,'code'=>'wallet_credit_acknowledgement_required','balance_cents'=>$out['balance'],'message'=>'Acknowledge wallet credit loss before deletion.'],422),default=>response()->json(['success'=>true,'data'=>$out])};
 }
 private function isAdmin(User $u):bool{return DB::table('admin_memberships')->where('user_id',$u->id)->exists()||(int)DB::table('admin_owner_registry')->where('id',1)->value('user_id')===(int)$u->id;}
 private function audit(Request $r,int $actor,string $event,array $meta):void{DB::table('admin_audit_logs')->insert(['id'=>(string)Str::uuid(),'actor_membership_id'=>$actor,'event'=>$event,'subject_membership_id'=>null,'metadata'=>json_encode($meta,JSON_THROW_ON_ERROR),'ip_fingerprint'=>hash_hmac('sha256','ip:'.(string)($r->ip()?:'unknown'),(string)config('app.key')),'created_at'=>now()]);}
}
