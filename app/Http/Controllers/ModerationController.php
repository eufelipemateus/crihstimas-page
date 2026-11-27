<?php
namespace App\Http\Controllers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
class ModerationController {
 private function authorizeAdmin(Request $request):void {
  $secret=config('campaign.admin_token');$actual=$request->bearerToken();
  abort_unless(is_string($secret)&&strlen($secret)>=32&&is_string($actual)&&hash_equals($secret,$actual),401);
 }
 public function report(Request $request,int $gift){
  $data=$request->validate(['reason'=>['required',Rule::in(['offensive','spam','privacy','other'])]]);
  abort_unless(DB::table('gifts')->where('id',$gift)->where('approved',true)->exists(),404);
  $hash=hash_hmac('sha256',(string)$request->ip(),config('app.key'));
  DB::table('gift_reports')->insertOrIgnore(['gift_id'=>$gift,'reason'=>$data['reason'],'reporter_hash'=>$hash,'status'=>'pending','created_at'=>now(),'updated_at'=>now()]);
  return response()->json(['received'=>true],202);
 }
 public function index(Request $request){
  $this->authorizeAdmin($request);
  $view=$request->validate(['view'=>['nullable',Rule::in(['reports','unpublished','published'])]])['view']??'reports';
  $pending=DB::table('gift_reports')->where('status','pending')->selectRaw('gift_id, COUNT(*) as reports')->groupBy('gift_id');
  $q=DB::table('gifts')->leftJoinSub($pending,'r','gifts.id','=','r.gift_id')->select('gifts.id','gifts.donor','gifts.source','gifts.message','gifts.approved','gifts.message_hidden','gifts.amount','gifts.received_at')->selectRaw('COALESCE(r.reports,0) as reports');
  if($view==='reports')$q->whereNotNull('r.gift_id');else $q->where('gifts.approved',$view==='published');
  $page=$q->orderByDesc('gifts.id')->paginate(30);
  $reasons=DB::table('gift_reports')->where('status','pending')->whereIn('gift_id',$page->getCollection()->pluck('id'))->select('gift_id','reason')->selectRaw('COUNT(*) as total')->groupBy('gift_id','reason')->get()->groupBy('gift_id');
  foreach($page->items() as $row)$row->reasons=$reasons->get($row->id,collect())->values();
  return response()->json($page)->header('Cache-Control','no-store');
 }
 public function update(Request $request,int $gift){
  $this->authorizeAdmin($request);
  $action=$request->validate(['action'=>['required',Rule::in(['approve','hide_gift','hide_message','restore_message','dismiss'])]] )['action'];
  DB::transaction(function()use($action,$gift){
   abort_unless(DB::table('gifts')->where('id',$gift)->lockForUpdate()->first(),404);
   $changes=match($action){'approve'=>['approved'=>true],'hide_gift'=>['approved'=>false],'hide_message'=>['message_hidden'=>true],'restore_message'=>['message_hidden'=>false],default=>[]};
   if($changes)DB::table('gifts')->where('id',$gift)->update($changes+['updated_at'=>now()]);
   if(in_array($action,['hide_gift','hide_message','dismiss'],true))DB::table('gift_reports')->where('gift_id',$gift)->where('status','pending')->update(['status'=>'resolved','updated_at'=>now()]);
  });
  return response()->json(['updated'=>true]);
 }
}
