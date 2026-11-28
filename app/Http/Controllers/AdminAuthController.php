<?php
namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AdminAuthController
{
 public function show()
 {
  if (Auth::check()) return redirect()->route('natal.admin.dashboard');
  return response()->view('admin-login')->header('Cache-Control','no-store, private');
 }

 public function login(Request $request)
 {
  if (Auth::check()) return redirect()->route('natal.admin.dashboard');
  $data = $request->validate([
   'email'=>'required|email:rfc|max:254',
   'password'=>'required|string|max:72',
  ],[
   'email.required'=>'Informe seu e-mail.',
   'email.email'=>'Informe um e-mail válido.',
   'password.required'=>'Informe sua senha.',
   'password.max'=>'Senha inválida.',
  ]);
  $data['email'] = mb_strtolower(trim($data['email']));
  if (!Auth::attempt($data)) {
   return back()->withErrors(['email'=>'E-mail ou senha incorretos.'])->withInput(['email'=>$data['email']]);
  }
  $request->session()->regenerate();
  return redirect()->route('natal.admin.dashboard');
 }

 public function dashboard()
 {
  return response()->view('moderation')->header('Cache-Control','no-store, private');
 }

 public function logout(Request $request)
 {
  Auth::logout();
  $request->session()->invalidate();
  $request->session()->regenerateToken();
  return redirect()->route('login');
 }
}
