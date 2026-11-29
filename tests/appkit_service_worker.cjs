const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm');
const handlers={};let calls=[],offline=false;
const context={URL,Response,console,self:{location:{origin:'https://fixture.example'},addEventListener:(n,f)=>handlers[n]=f},caches:{open:async()=>{throw Error('private page must never open cache')}},fetch:async(r,o)=>{calls.push(o);if(offline)throw Error('offline');return new Response('private fixture')}};
vm.createContext(context);vm.runInContext(fs.readFileSync('sw.js','utf8'),context);
assert.equal(context.isStaticAsset('https://fixture.example/assets/css/app.css?v=7'),true);
for(const u of ['https://fixture.example/app/private.js','https://other.example/assets/css/app.css','https://fixture.example/assets/uploads/private.png','https://fixture.example/assets/css/app.css?token=x'])assert.equal(context.isStaticAsset(u),false);
async function main(){let pending;handlers.fetch({request:{method:'GET',mode:'navigate',url:'https://fixture.example/app/plan'},respondWith:p=>pending=p});assert.equal(await(await pending).text(),'private fixture');assert.equal(calls[0].cache,'no-store');offline=true;handlers.fetch({request:{method:'GET',mode:'navigate',url:'https://fixture.example/app/plan'},respondWith:p=>pending=p});let r=await pending;assert.equal(r.status,503);assert.doesNotMatch(await r.text(),/private fixture/);console.log('Public-only cache and private navigation tests passed');}
main().catch(e=>{console.error(e);process.exitCode=1});
