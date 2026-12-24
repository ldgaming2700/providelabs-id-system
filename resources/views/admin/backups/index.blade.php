<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="referrer" content="no-referrer">
<title>Database Backups | Providelabs</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#f4f6f8;color:#172033;font:15px/1.5 Arial,sans-serif}main{max-width:1250px;margin:32px auto;padding:0 16px}h1{font-size:28px;margin:0}h2{font-size:19px;margin:0 0 12px}header{display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:12px;margin-bottom:24px}section{background:white;border:1px solid #dfe4ea;border-radius:12px;padding:18px;margin-bottom:18px}label{display:block;font-weight:bold;margin:10px 0 4px}input,select{font:inherit;padding:9px;border:1px solid #cbd5e1;border-radius:6px;max-width:100%;min-height:40px}button,.btn{font:inherit;font-weight:bold;background:#1d4ed8;color:white;border:0;border-radius:7px;padding:10px 14px;text-decoration:none;cursor:pointer;display:inline-block}button.danger{background:#b91c1c}.secondary{background:#475569}.muted{color:#64748b}.alert{padding:12px;border-radius:7px;background:#fef3c7;color:#78350f;margin-bottom:12px}.ok{background:#dcfce7;color:#166534}.error{background:#fee2e2;color:#991b1b}.scroll{overflow:auto}table{border-collapse:collapse;width:100%;min-width:780px;text-align:left}th,td{padding:12px 8px;border-bottom:1px solid #e2e8f0;vertical-align:top}td form{margin:0 0 8px;display:flex;gap:5px;flex-wrap:wrap}td input{width:165px}code{overflow-wrap:anywhere;font-size:11px}small{display:block}.fields{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:14px}.fields input,.fields select{width:100%}nav{display:flex;gap:8px;flex-wrap:wrap}summary{cursor:pointer;font-weight:bold}.pill{display:inline-block;background:#e2e8f0;border-radius:12px;padding:2px 8px;font-weight:bold}.ready{background:#dcfce7;color:#166534}.failed,.delete_failed{background:#fee2e2;color:#991b1b}details{margin:4px 0}.actions{min-width:235px}
</style>
</head>
<body>
<main>
<header><div><div class="muted">Providelabs ID System / Administration</div><h1>Database backups</h1></div><nav><a class="btn secondary" href="{{ route('admin.cardholders.manage') }}">Cardholder management</a><a class="btn secondary" href="{{ route('admin.backups.index') }}">Refresh</a></nav></header>
@if(session('success'))<div class="alert ok">{{session('success')}}</div>@endif
@if($errors->any())<div class="alert error"><ul>@foreach($errors->all() as $error)<li>{{$error}}</li>@endforeach</ul></div>@endif
<section>
<h2>Create backup</h2>
<p class="muted">Backups run in the background. A full ZIP contains database SQL, referenced cardholder photos, deployed ID templates and an encrypted checksum manifest. Save the ZIP passphrase somewhere secure; it cannot be recovered here.</p>
<form action="{{route('admin.backups.store')}}" method="POST" autocomplete="off" id="create-backup">
@csrf
<div class="fields">
<div><label for="kind">Backup type</label><select name="kind" id="kind"><option value="full">Encrypted full backup (.zip)</option>@if($sqlAllowed)<option value="sql">Database SQL only (.sql)</option>@endif</select></div>
<div><label for="current_password">Administrator password</label><input id="current_password" name="current_password" type="password" required maxlength="1024" autocomplete="current-password"></div>
<div data-archive><label for="password">Separate ZIP passphrase</label><input id="password" type="password" name="password" required minlength="16" maxlength="128" autocomplete="new-password"></div>
<div data-archive><label for="password_confirmation">Confirm ZIP passphrase</label><input id="password_confirmation" type="password" name="password_confirmation" required minlength="16" maxlength="128" autocomplete="new-password"></div>
</div>
<p id="sql-note" class="alert" hidden>SQL is not password-encrypted. It contains sensitive records and potentially credential hashes. Keep it in encrypted, restricted storage.</p>
<p class="muted">Server retention: {{config('providelabs-backup.retention_days')}} days after completion. Downloads and deletions require your account password again.</p>
<button type="submit">Queue backup</button>
</form>
</section>
<section>
<h2>Backup history</h2>
<div class="scroll"><table><thead><tr><th>Backup</th><th>Status</th><th>Created</th><th>Size / expiry</th><th>Actions</th></tr></thead><tbody>
@forelse($backups as $b)
<tr><td><strong>{{$b->kind === 'full' ? 'Encrypted ZIP' : 'SQL export'}}</strong><small class="muted">Admin #{{$b->requested_by}}</small><code>{{$b->id}}</code></td><td><span class="pill {{$b->status}}">{{ucfirst(str_replace('_',' ',$b->status))}}</span>@if($b->failure)<small>{{$b->failure}}</small>@endif</td><td>{{$b->created_at}}</td><td>@if($b->bytes){{number_format($b->bytes / 1048576,2)}} MB
@endif<small>{{$b->expires_at ?? '—'}}</small>@if($b->sha256)<details><summary>SHA-256</summary><code>{{$b->sha256}}</code></details>@endif</td>
<td class="actions">
@if($b->status === 'ready' && $b->expires_at && now()->lt($b->expires_at) && ($b->kind !== 'sql' || $sqlAllowed))
<details><summary>Download</summary><form method="POST" action="{{route('admin.backups.download',$b->id)}}">@csrf<input type="password" name="current_password" aria-label="Administrator password" placeholder="Account password" autocomplete="current-password" required><button>Download</button></form></details>
@endif
@if(in_array($b->status,['ready','failed','expired','delete_failed'],true))
<details><summary>Delete stored copy</summary><form method="POST" action="{{route('admin.backups.destroy',$b->id)}}">@csrf @method('DELETE')<input type="password" name="current_password" aria-label="Administrator password" placeholder="Account password" autocomplete="current-password" required><button class="danger">Delete</button></form></details>
@endif
</td></tr>
@empty<tr><td colspan="5">No backups have been requested.</td></tr>@endforelse
</tbody></table></div>
<nav style="margin-top:12px">@if($backups->previousPageUrl())<a class="btn secondary" href="{{$backups->previousPageUrl()}}">Previous</a>@endif<span>Page {{$backups->currentPage()}} of {{$backups->lastPage()}}</span>@if($backups->nextPageUrl())<a class="btn secondary" href="{{$backups->nextPageUrl()}}">Next</a>@endif</nav>
</section>
<section><h2>Recent audit activity</h2><div class="scroll"><table><thead><tr><th>Time</th><th>Event</th><th>Admin ID</th><th>Backup ID</th></tr></thead><tbody>
@forelse($events as $event)<tr><td>{{$event->created_at}}</td><td>{{str_replace('_',' ',$event->action)}}</td><td>{{$event->user_id ?? 'System'}}</td><td><code>{{$event->backup_id ?? '—'}}</code></td></tr>@empty<tr><td colspan="4">No events recorded.</td></tr>@endforelse
</tbody></table></div></section>
</main>
<script>
const kind=document.getElementById('kind');
function syncFields(){const full=kind.value==='full';document.querySelectorAll('[data-archive]').forEach(box=>{box.hidden=!full;const input=box.querySelector('input');input.disabled=!full;input.required=full;if(!full)input.value='';});document.getElementById('sql-note').hidden=full;}
kind.addEventListener('change',syncFields);syncFields();
document.querySelectorAll('form').forEach(form=>form.addEventListener('submit',()=>{const button=form.querySelector('button');if(button){button.disabled=true;button.textContent='Processing…';}setTimeout(()=>{if(button){button.disabled=false;button.textContent=form.id==='create-backup'?'Queue backup':form.querySelector('input[name="_method"]')?'Delete':'Download';}},5000);}));
</script>
</body>
</html>
