// Candidate overlay only. Native Umami 3.5.1 endpoint; block this route at the public/private browser guard.
import { createHmac, timingSafeEqual } from 'node:crypto';
import { hash, secret } from '@/lib/crypto';
import { createSecureToken } from '@/lib/jwt';
import { saveAuth } from '@/lib/auth';
import { hasDefaultPassword } from '@/lib/password';
import { getTwoFactorRequiredReason } from '@/lib/two-factor/policy';
import { getUser } from '@/queries/prisma';
import prisma from '@/lib/prisma';
import redis from '@/lib/redis';
const spent = new Map<string, number>();
const noStore={'Cache-Control':'no-store'};
export async function POST(req:Request){
 const deny=(status=403)=>Response.json({error:'denied'},{status,headers:noStore});
 const key=process.env.ANDY_NATIVE_LAUNCH_HMAC,expected=process.env.ANDY_NATIVE_LAUNCH_USER_ID;
 if(!key||!/^[a-f0-9]{64}$/.test(key)||!expected||req.headers.get('origin')||req.headers.get('cookie'))return deny();
 const raw=await req.text();if(raw.length>1024)return deny();
 const h=req.headers.get('x-andy-native-launch-signature')||'';
 const mac=createHmac('sha256',Buffer.from(key,'hex')).update('andy-native-launch-v1\n'+raw).digest('hex');
 if(!/^[a-f0-9]{64}$/.test(h)||!timingSafeEqual(Buffer.from(h,'hex'),Buffer.from(mac,'hex')))return deny();
 let p;try{p=JSON.parse(raw)}catch{return deny()}
 const now=Date.now();if(Object.keys(p).sort().join(',')!=='expiresAt,jti,nativeId'||p.nativeId!==expected||!/^[a-f0-9-]{36}$/.test(p.jti)||!Number.isSafeInteger(p.expiresAt)||p.expiresAt<=now||p.expiresAt>now+30000)return deny();
 for(const [id,exp] of spent)if(exp<=now)spent.delete(id);if(spent.has(p.jti)||spent.size>=1000)return deny();spent.set(p.jti,p.expiresAt);
 const user=await getUser(expected,{includePassword:true});if(!user||user.role!=='view-only'||hasDefaultPassword(user))return deny();
 const enrolled=await prisma.client.twoFactorAuth.findUnique({where:{userId:expected}});
 if(enrolled?.isEnabled||await getTwoFactorRequiredReason(expected))return Response.json({needsMfa:true},{headers:noStore});
 // Use only Umami's native password fingerprint and token issuance. Never export password/hash.
 const payload={userId:user.id,role:user.role,pwd:hash(user.password)};
 const token=redis.enabled?await saveAuth(payload,3600):createSecureToken(payload,secret(),{expiresIn:'1h'});
 return Response.json({nativeId:user.id,role:user.role,token},{headers:noStore});
}
