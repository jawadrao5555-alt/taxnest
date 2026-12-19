import { test } from 'node:test';
import assert from 'node:assert/strict';
import { checkProduction } from './production-readonly.mjs';

const key = 'fixture-key-not-real';
const externalId = 'Invoice-AbC';
const fake = (content, status, type) => new Response(content, {status, headers: {'content-type':type}});

test('guide uses fixed HTTPS production origin and GET for each supported route', async () => {
    for (const service of ['fbr_pos','fbr_di','pra_eims']) {
        const out = await checkProduction({service, action:'guide', key}, async (url, opt) => {
            assert.equal(url, 'https://taxnest.pk/api/connect/v1/production/' + service + '/guide');
            assert.equal(opt.method, 'GET');
            assert.equal(opt.redirect, 'error');
            assert.equal(opt.headers.Authorization, 'Bearer ' + key);
            assert.equal(opt.headers['X-Connect-External-Invoice-Id'], undefined);
            assert.equal(opt.body, undefined);
            return fake('<p>Private guide</p>', 200, 'text/html; charset=UTF-8');
        });
        assert.equal(out.documentReceived, true);
        assert.ok(!JSON.stringify(out).includes('Private guide'));
    }
});

test('original recovery preserves case, never logs identifiers and separates local from central status', async () => {
    const out = await checkProduction({service:'fbr_pos', action:'recover', key, externalId}, async (url,opt) => {
        assert.match(url, /\/fbr_pos\/invoices\/recovery$/);
        assert.equal(opt.method,'GET');
        assert.equal(opt.headers['X-Connect-External-Invoice-Id'], externalId);
        return fake(JSON.stringify({service:'fbr_pos',environment:'production',status:'ims_local_accepted',reported:false,fiscal_number:'private-fiscal',reference:externalId}), 200, 'application/json');
    });
    assert.equal(out.reported,false);
    assert.equal(out.fiscalNumberPresent,true);
    for (const privateValue of [key, externalId, 'private-fiscal']) assert.ok(!JSON.stringify(out).includes(privateValue));
});

test('receipt is read only, IMS scoped, and body is not displayed', async () => {
    const out = await checkProduction({service:'fbr_pos',action:'receipt',key,externalId}, async (url,opt) => {
        assert.match(url,/\/fbr_pos\/invoices\/receipt$/);
        assert.equal(opt.method,'GET');
        return fake('private receipt',200,'application/pdf');
    });
    assert.equal(out.documentReceived,true);
    assert.ok(!JSON.stringify(out).includes('private receipt'));
});

test('invalid actions, hostile scopes, malformed credentials or missing originals never make requests', async () => {
    for (const input of [
        {service:'https://other.invalid',action:'guide',key}, {service:'fbr_pos',action:'submit',key},
        {service:'fbr_di',action:'receipt',key,externalId}, {service:'pra_eims',action:'recover',key},
        {service:'fbr_pos',action:'guide',key:'bad\nkey'}, {service:'fbr_pos',action:'guide',key,externalId},
    ]) await assert.rejects(checkProduction(input, () => assert.fail('No request permitted')));
});

test('redirects and transport failures are not followed or retried; errors redact transport messages', async () => {
    let calls=0;
    await assert.rejects(checkProduction({service:'fbr_pos',action:'guide',key}, async (_,opt) => {
        calls++;
        assert.equal(opt.redirect,'error');
        throw new Error('secret ' + key);
    }), error => !error.message.includes(key));
    assert.equal(calls,1);
});

test('wrong branch and unexpected HTML are not treated as successful recovery', async () => {
    for (const [status,type] of [[404,'application/json'], [200,'text/html']]) {
        const out=await checkProduction({service:'pra_eims',action:'recover',key,externalId}, async () => fake('private server text',status,type));
        assert.equal(out.ok,false);
        assert.ok(!JSON.stringify(out).includes('private server text'));
    }
});

test('a 2xx response in the wrong environment or service is not evidence', async () => {
    for (const [environment, service] of [['sandbox','fbr_pos'],['production','fbr_di']]) {
        const out = await checkProduction({service:'fbr_pos',action:'recover',key,externalId}, async () =>
            fake(JSON.stringify({environment,service,status:'accepted',fiscal_number:'private-fiscal'}),200,'application/json'));
        assert.equal(out.ok,false);
        assert.equal(out.fiscalNumberPresent,undefined);
    }
});

test('diagnostics distinguish request, TaxNest and evidence without printing private response detail', async () => {
    const input = {service:'fbr_di',action:'recover',key,externalId};
    for (const [http, source] of [[422, 'request'], [404, 'unknown']]) {
        const out = await checkProduction(input, async (_, options) => {
            assert.equal(options.headers['X-Connect-Diagnostics'], '1');
            return fake('secret error response', http, 'application/json');
        });
        assert.equal(out.diagnostic.source, source);
        assert.ok(!JSON.stringify(out).includes('secret error response'));
    }
    const out = await checkProduction(input, async () =>
        fake(JSON.stringify({environment:'production',service:'fbr_di',status:'received',diagnostic:{
            reason:'dispatch_paused',source:'untrusted',message:'private provider details',
        }}),200,'application/json'));
    assert.equal(out.diagnostic.source, 'taxnest');
    assert.ok(!JSON.stringify(out).includes('private provider details'));
});
