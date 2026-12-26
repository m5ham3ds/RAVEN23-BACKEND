<?php
namespace App\Http\Middleware;
use Closure;use Illuminate\Http\Request;use Illuminate\Support\Facades\DB;use Illuminate\Support\Facades\Schema;use Symfony\Component\HttpFoundation\Response;
final class RequireActiveUserAccount {
 public function handle(Request $r,Closure $next):Response {
  $u=$r->user();if(!$u)return response()->json(['success'=>false,'message'=>'Authentication required.'],401);
  if(Schema::hasTable('user_account_statuses')&&DB::table('user_account_statuses')->where('user_id',$u->getKey())->value('status')==='suspended')
   return response()->json(['success'=>false,'code'=>'account_suspended','message'=>'This account is suspended. Contact support.'],403)->header('Cache-Control','no-store');
  return $next($r);
 }
}
