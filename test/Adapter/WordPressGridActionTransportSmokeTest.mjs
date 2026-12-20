// CLI regression for real template request mapping and the deployed shared AjaxAdapter.
// Run alongside WordPressGridActionTransportSmokeTest.php, which verifies actual PHP URLs.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { Buffer } from 'node:buffer';

const modules = new URL('../../../', import.meta.url);
const source = path => readFile(new URL(path, modules), 'utf8');
const adapterSource = await source('ClientStack/assets/modulargrid/adapters/AjaxAdapter.js');
const { AjaxAdapter } = await import('data:text/javascript;base64,' + Buffer.from(adapterSource).toString('base64'));

globalThis.window = { location: { href: 'https://wordpress.example.invalid/wp-admin/admin.php?page=base3-tools' } };
const templates = {
	log: await source('ClientStack/tpl/Display/LogAdminDisplay.php'),
	jobs: await source('ClientStack/tpl/Display/JobsAdminDisplay.php'),
	service: await source('MissionBay/tpl/Display/ServiceConfigGrid.php')
};

// Evaluate only the actual mapRequest callbacks (no PHP rendering or DOM fixture).
function arrowMap(template, scope) {
	const match = template.match(/mapRequest:\s*(\(\)\s*=>\s*\(\{[^\n]*\}\)),/);
	assert.ok(match, 'Expected a fixed grid request mapper');
	return Function('scope', 'return ' + match[1])(scope);
}
function serviceMap(template, filters) {
	const match = template.match(/mapRequest\(request\)\s*\{([\s\S]*?)\n\s*\},\s*\n\s*mapResponse/);
	assert.ok(match, 'Expected a service grid request mapper');
	return Function('grid', 'request', match[1]).bind(null, { getState: () => ({ filters }) });
}

const scope = { value: 'system' };
const filters = { driver: 'fixture-driver', connection: 'off', status: 'connection_off' };
const scenarios = [
	['logadmindisplay', 'tail', arrowMap(templates.log, scope)],
	['jobsadmindisplay', 'list', arrowMap(templates.jobs)],
	...['llmconfigdisplay', 'embeddingconfigdisplay', 'speechtotextconfigdisplay', 'texttospeechconfigdisplay',
		'imageconfigdisplay', 'searchconfigdisplay', 'parserserviceconfigdisplay', 'vectorstoreconfigdisplay',
		'vectorsearchconfigdisplay'].map(name => [name, 'list', serviceMap(templates.service, filters)])
];
const query = { page: 2, pageSize: 50, search: 'preset', sortKey: 'name', sortDirection: 'desc' };
for (const [name, action, mapRequest] of scenarios) {
	const hostUrls = [
		['wordpress', 'https://wordpress.example.invalid/wp-admin/admin-ajax.php?' +
			new URLSearchParams({ action: 'base3_dispatch', name, out: 'json', _wpnonce: 'test-admin-nonce', base3_action: action })],
		['standalone', 'https://base3.example.invalid/?' + new URLSearchParams({ name, out: 'json', action })],
		['ilias', 'https://ilias.example.invalid/index.php?' + new URLSearchParams({ baseClass: 'ilUIPluginRouterGUI', cmdClass: 'ilBase3IliasAdapterAjaxGUI', cmd: 'dispatch', name, out: 'json', action })]
	];
	for (const [host, url] of hostUrls) {
		const adapter = new AjaxAdapter({ url, mapRequest, fetchOptions: { credentials: 'same-origin' } });
		let denied = false;
		let requests = 0;
		const verifyUrl = (actual, options) => {
			requests++;
			const params = new URL(actual).searchParams;
			assert.equal(options.method, 'GET');
			assert.equal(params.get('name'), name);
			assert.equal(params.get('out'), 'json');
			assert.equal(params.get('action'), host === 'wordpress' ? 'base3_dispatch' : action, name + ': transport route overwritten');
			if (host === 'wordpress') {
				assert.equal(params.get('base3_action'), action);
				assert.equal(params.get('_wpnonce'), 'test-admin-nonce');
			}
			if (host === 'ilias') assert.equal(params.get('cmd'), 'dispatch');
			if (action === 'tail') {
				assert.equal(params.get('scope'), scope.value);
				assert.equal(params.get('num'), '100');
			} else if (name !== 'jobsadmindisplay') {
				assert.equal(params.get('page'), String(query.page));
				assert.equal(params.get('pageSize'), '50');
				assert.equal(params.get('search'), 'preset');
				assert.equal(params.get('sort'), 'name');
				assert.equal(params.get('direction'), 'desc');
				assert.equal(params.get('filters[driver]'), filters.driver);
				assert.equal(params.get('filters[connection]'), filters.connection);
				assert.equal(params.get('filters[status]'), filters.status);
			}
		};
		globalThis.fetch = async (actual, options) => {
			verifyUrl(actual, options);
			return denied ? new Response('', { status: 403 })
				: Response.json({ data: [{ id: 'existing' }], total: 1 });
		};
		assert.deepEqual((await adapter.load(query)).rows, [{ id: 'existing' }]);
		// Revocation is still an error, never a successful empty list or a retry.
		denied = true;
		await assert.rejects(adapter.load(query), error => error.status === 403);
		assert.equal(requests, 2);
	}
}
// The unaffected Connections grid uses a POST JSON body with the same host route.
const connectionTemplate = await source('MissionBay/tpl/Display/ConnectionConfigDisplay.php');
const connectionRequest = connectionTemplate.match(/mapRequest\(request\)\s*\{([^\n]*)\},/);
assert.ok(connectionRequest, 'Expected the Connections request mapper');
const mapConnection = Function('grid', 'request', connectionRequest[1]).bind(null, { getState: () => ({ filters }) });
const connectionAdapter = new AjaxAdapter({
	url: 'https://wordpress.example.invalid/wp-admin/admin-ajax.php?action=base3_dispatch&name=connectionconfigdisplay&out=json&_wpnonce=test-admin-nonce',
	method: 'POST',
	mapRequest: mapConnection
});
globalThis.fetch = async (actual, options) => {
	const params = new URL(actual).searchParams;
	assert.equal(options.method, 'POST');
	assert.equal(params.get('action'), 'base3_dispatch');
	assert.equal(params.get('name'), 'connectionconfigdisplay');
	assert.equal(params.get('_wpnonce'), 'test-admin-nonce');
	assert.equal(params.has('base3_action'), false);
	assert.deepEqual(JSON.parse(options.body), {
		action: 'list', page: 2, pageSize: 50, search: 'preset', sort: 'name', direction: 'desc', filters
	});
	return Response.json({ data: [{ id: 'existing-connection' }], total: 1 });
};
assert.deepEqual((await connectionAdapter.load(query)).rows, [{ id: 'existing-connection' }]);
console.log('WordPressGridActionTransportSmokeTest OK: 11 GET grid mappers, 3 host URLs, HTTP 403 propagation and unchanged Connections POST.');
