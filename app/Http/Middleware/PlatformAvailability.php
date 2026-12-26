<?php
namespace App\Http\Middleware;
use Closure;use Illuminate\Http\Request;use Illuminate\Support\Facades\DB;use Illuminate\Support\Facades\Schema;use Symfony\Component\HttpFoundation\Response;
final class PlatformAvailability {
 public function handle(Request $r,Closure $next):Response {
  if($r->is('api/v1/admin/*')||$r->is('api/v1/health')||$r->is('up')||$r->is('ready'))return $next($r);
  if(!Schema::hasTable('admin_runtime_settings'))return $next($r);
  $raw=DB::table('admin_runtime_settings')->where('setting_key','maintenance_mode')->value('setting_value');
  if(!is_string($raw)||json_decode($raw,true)!==true)return $next($r);
  $v=DB::table('admin_runtime_settings')->where('setting_key','maintenance_message')->value('setting_value');$message=is_string($v)?json_decode($v,true):null;
  return response()->json(['success'=>false,'code'=>'maintenance_mode','message'=>is_string($message)&&trim($message)!==''?$message:'RAVEN23 is temporarily unavailable for maintenance.'],503,['Retry-After'=>'300','Cache-Control'=>'no-store']);
 }
}
