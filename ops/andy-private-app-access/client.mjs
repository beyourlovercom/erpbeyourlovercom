import https from 'node:https';
import { createHash, createHmac, randomBytes } from 'node:crypto';

const path = '/internal/andy-app-access/check';
const decisionIdPattern = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const deny = reason => ({ allow: false, reason });

export class AndyAppAccessClient {
    #origin;
    #app;
    #id;
    #identity;
    #key;
    #ca;
    #timeout;

    constructor({ origin, app, erpUserId, identity, keyHex, ca, timeoutMs = 3000 }) {
        const target = new URL(origin);
        if (target.protocol !== 'https:' || target.username || target.password || target.pathname !== '/' || target.search || target.hash) {
            throw new Error('A fixed HTTPS origin without credentials or path is required');
        }
        if (!['analytics', 'seo'].includes(app) || !Number.isSafeInteger(erpUserId) || erpUserId < 1 ||
            typeof identity !== 'string' || identity.length > 254 || identity !== identity.trim().toLowerCase() ||
            !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(identity) ||
            typeof keyHex !== 'string' || !/^[a-f0-9]{64}$/i.test(keyHex) ||
            !Number.isInteger(timeoutMs) || timeoutMs < 100 || timeoutMs > 10000) {
            throw new Error('Invalid private policy configuration');
        }
        this.#origin = target;
        this.#app = app;
        this.#id = erpUserId;
        this.#identity = identity;
        this.#key = Buffer.from(keyHex, 'hex');
        this.#ca = ca;
        this.#timeout = timeoutMs;
    }

    // A fresh decision for each protected action. Never forward any browser cookie,
    // native token or authorization header; never follow redirects or cache allow.
    async check() {
        const issuedAt = Math.floor(Date.now() / 1000);
        const nonce = randomBytes(16).toString('hex');
        const raw = Buffer.from(JSON.stringify({ app: this.#app, erp_user_id: this.#id, identity: this.#identity, issued_at: issuedAt, nonce }));
        const canonical = ['andy-app-access-v1', 'POST', path, this.#app, String(issuedAt), nonce, createHash('sha256').update(raw).digest('hex')].join('\n');
        const signature = createHmac('sha256', this.#key).update(canonical).digest('hex');

        let response;
        try {
            response = await this.#request(raw, signature);
        } catch {
            return deny('transport_unavailable');
        }
        if (response.status !== 200) return deny('policy_denied');
        let body;
        try {
            body = JSON.parse(response.body);
        } catch {
            return deny('invalid_response');
        }
        if (!body || body.allow !== true || body.app !== this.#app || body.erp_user_id !== this.#id || !decisionIdPattern.test(body.decision_id ?? '') ||
            typeof body.expires_at !== 'string') return deny('policy_denied');
        const expires = Date.parse(body.expires_at);
        const remaining = expires - Date.now();
        if (!Number.isFinite(remaining) || remaining <= 0 || remaining > 10000) return deny('expired_response');
        return { allow: true, decisionId: body.decision_id, expiresAt: body.expires_at };
    }

    #request(raw, signature) {
        return new Promise((resolve, reject) => {
            const req = https.request(new URL(path, this.#origin), {
                method: 'POST',
                rejectUnauthorized: true,
                ca: this.#ca,
                agent: false,
                headers: {
                    'Content-Type': 'application/json',
                    'Content-Length': raw.length,
                    'Accept': 'application/json',
                    'X-Andy-App-Signature': signature,
                },
            }, res => {
                const chunks = [];
                let bytes = 0;
                res.on('data', chunk => {
                    bytes += chunk.length;
                    if (bytes > 8192) {
                        req.destroy(new Error('response limit'));
                        return;
                    }
                    chunks.push(chunk);
                });
                res.on('end', () => resolve({ status: res.statusCode, body: Buffer.concat(chunks).toString('utf8') }));
                res.on('error', reject);
            });
            const timer = setTimeout(() => req.destroy(new Error('policy timeout')), this.#timeout);
            req.on('error', reject);
            req.on('close', () => clearTimeout(timer));
            req.end(raw);
        });
    }
}
