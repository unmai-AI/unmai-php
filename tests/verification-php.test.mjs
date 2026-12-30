import {test} from 'node:test';
import assert from 'node:assert/strict';
import {createServer} from 'node:https';
import {execFile} from 'node:child_process';
import {promisify} from 'node:util';
import {mkdtempSync,readFileSync,rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';

test('PHP client sends and verifies via HTTPS',async t=>{
  const run=promisify(execFile);
  const dir=mkdtempSync(join(tmpdir(),'unmai-verify-'));
  const cert=join(dir,'cert'), key=join(dir,'key');
  t.after(()=>rmSync(dir,{recursive:true,force:true}));
  await run('openssl',['req','-x509','-newkey','rsa:2048','-nodes','-keyout',key,'-out',cert,'-days','1','-subj','/CN=localhost','-addext','subjectAltName=IP:127.0.0.1']);
  const id='11111111-2222-3333-4444-555555555555';
  const requests=[];
  const server=createServer({key:readFileSync(key),cert:readFileSync(cert)},async(req,res)=>{
    let raw='';
    for await(const chunk of req) raw+=chunk;
    requests.push([req.url,req.headers.authorization,JSON.parse(raw)]);
    const check=req.url.endsWith('/verify');
    res.writeHead(check?200:201,{'Content-Type':'application/json'});
    res.end(JSON.stringify({data:{id,magic_link:true,conversation_id:24,status:check?'verified':'sent',single_use:true}}));
  });
  await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
  t.after(()=>server.close());
  const {stdout}=await run('php',['-d','curl.cainfo='+cert,'-d','openssl.cafile='+cert,'-r',String.raw`
    require "Verification.php";
    $v=new \Unmai\Auth\Verification("wsk_example","https://127.0.0.1:".$argv[1]);
    $pending=$v->send("email","user@example.org",true,conversationId:24);
    $v->send("email","user@example.org",true,conversationId:24,magicLink:true);
    $v->verifyMagicLink($pending["id"],str_repeat("a",64),24);
    echo $v->verify($pending["id"],"123456",24)["status"];
  `,String(server.address().port)],{env:{...process.env,SSL_CERT_FILE:cert}});
  assert.equal(stdout,'verified');
  const path='/api/v1/verifications/otp';
  assert.deepEqual(requests,[
    [path,'Bearer wsk_example',{channel:'email',email:'user@example.org',consent:true,conversation_id:24}],
    [path,'Bearer wsk_example',{channel:'email',email:'user@example.org',consent:true,conversation_id:24,magic_link:true}],
    [path+'/'+id+'/verify','Bearer wsk_example',{magic_token:'a'.repeat(64),conversation_id:24}],
    [path+'/'+id+'/verify','Bearer wsk_example',{otp:'123456',conversation_id:24}]
  ]);
});
