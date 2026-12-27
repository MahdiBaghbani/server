/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { ShareType } from '@nextcloud/sharing'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import SharingDetailsTab from '../views/SharingDetailsTab.vue'
import SharingInput from './SharingInput.vue'
import ShareDetails from '../mixins/ShareDetails.js'
import ShareRequests from '../mixins/ShareRequests.js'
import SharesMixin from '../mixins/SharesMixin.js'
import Share from '../models/Share.ts'

vi.mock('@nextcloud/capabilities', () => ({
	getCapabilities: () => ({ files_sharing: { sharee: {}, public: { enabled: true } } }),
}))

const shareWith = 'a@issuer.example/realm@cloud.example'
const ocmContact = 'ocm:' + 'a'.repeat(64)

const legacy = {
	name: 'Alice',
	uuid: 'card',
	value: { shareType: ShareType.Remote, shareWith, user: 'a', server: 'issuer.example/realm@cloud.example' },
}
const marked = {
	name: 'Alice',
	uuid: 'card',
	value: { shareType: ShareType.Remote, shareWith, user: 'a@issuer.example/realm', server: 'cloud.example', ocmContact },
}

const alias = {
	name: 'Alice',
	uuid: 'card',
	value: { shareType: ShareType.Remote, shareWith: 'alias@other.example', user: 'a@issuer.example/realm', server: 'cloud.example' },
}

/**
 * @param suggestion The search result
 * @param suggestion.value The search result value
 */
function savedShare({ value }: typeof alias) {
	return new Share({
		id: '42',
		share_type: value.shareType,
		share_with: value.shareWith,
		share_with_user: value.user,
		share_with_server: value.server,
	})
}

/**
 * @param share The share passed to the details view
 */
function title(share: Share) {
	return SharingDetailsTab.computed.title.call({ share, config: {} } as never)
}

/**
 * @param isExternal Whether to search for external recipients
 */
function buildInput(isExternal: boolean) {
	return {
		...ShareDetails.methods,
		...SharingInput.methods,
		config: { showFederatedSharesAsInternal: !isExternal, maxAutocompleteResults: 25 },
		externalResults: [],
		fileInfo: { type: 'dir' },
		isExternal,
		linkShares: [],
		shares: [] as object[],
		suggestions: [] as Record<string, unknown>[],
		$emit: vi.fn(),
	}
}

/**
 * @param share The share passed to the details view
 */
async function save(share: Share) {
	const ctx = {
		...SharesMixin.methods,
		...ShareRequests.methods,
		...SharingDetailsTab.methods,
		share,
		path: '/foo',
		fileInfo: {},
		config: {},
		bundledPermissions: { ALL: 31, ALL_FILE: 15 },
		sharingPermission: '31',
		isFolder: true,
		isNewShare: true,
		updateQueue: { add: (update: () => Promise<void>) => update() },
		getNode: vi.fn(),
		$emit: vi.fn(),
		$refs: {},
	}
	await SharingDetailsTab.methods.saveShare.call(ctx)
	return ctx.$emit.mock.calls.find(([event]) => event === 'add:share')?.[1]
}

describe('SharingInput OCM contacts', () => {
	beforeEach(() => {
		vi.stubGlobal('t', t)
	})

	afterEach(() => {
		vi.restoreAllMocks()
		vi.unstubAllGlobals()
	})

	it.each([false, true])('offers and submits every destination (external: %s)', async (isExternal) => {
		const results = [legacy, marked, alias]
		const get = vi.spyOn(axios, 'get').mockResolvedValue({ data: { ocs: { data: { exact: { remotes: results } } } } })
		const post = vi.spyOn(axios, 'post')
		const put = vi.spyOn(axios, 'put').mockResolvedValue({ data: { ocs: { data: {} } } })
		const input = buildInput(isExternal)

		await input.getSuggestions('alice')
		await input.getSuggestions('alice', true)
		expect(get.mock.calls.map(([, options]) => options?.params.ocmContacts)).toEqual([true, true])
		expect(input.suggestions[1]).toMatchObject({ shareWith, subname: 'on cloud.example (a@issuer.example/realm)' })

		for (const suggestion of input.suggestions) {
			await input.openSharingDetails(suggestion)
		}
		const selected = input.$emit.mock.calls.map(([, { share }]) => share)
		const titles = [
			'Share with a on remote server issuer.example/realm@cloud.example',
			'Share with a@issuer.example/realm on remote server cloud.example',
			'Share with a@issuer.example/realm on remote server cloud.example',
		]
		expect(selected.map(title)).toEqual(titles)

		const created: Share[] = []
		for (const [index, share] of selected.entries()) {
			post.mockResolvedValueOnce({ data: { ocs: { data: savedShare(results[index]!).state } } })
			created.push(await save(share))
		}
		expect(post.mock.calls.map(([, body]) => body)).toMatchObject([
			{ shareWith, ocmContact: undefined },
			{ shareWith, ocmContact },
			{ shareWith: 'alias@other.example', ocmContact: undefined },
		])
		expect(put).toHaveBeenCalledTimes(3)
		expect(created.map(title)).toEqual(titles)
	})

	it.each([
		['legacy', savedShare(legacy), [marked, alias]],
		['marked', savedShare(marked), [legacy]],
		['alias', savedShare(alias), [legacy]],
	])('hides only the destination of an existing %s share', (_, share, expected) => {
		const input = buildInput(true)
		input.shares = [share]
		expect(input.filterOutExistingShares([legacy, marked, alias])).toEqual(expected)
	})

	it.each([
		['host case', 'cloud.example/Team', 'a', 'CLOUD.example/Team', true],
		['default port', 'cloud.example', 'a', 'cloud.example:443', true],
		['IPv6 default port', '[2001:db8::a]', 'a', '[2001:DB8::A]:443', true],
		['IPv6 group', '[2001:db8::]', 'a', '[2001:db8::443]', false],
		['user case', 'cloud.example', 'A', 'cloud.example', false],
		['path case', 'cloud.example/Team', 'a', 'cloud.example/team', false],
		['other port', 'cloud.example', 'a', 'cloud.example:8443', false],
		['HTTP', 'cloud.example', 'a', 'http://cloud.example', false],
		['HTTP port', 'http://cloud.example', 'a', 'http://cloud.example:443', false],
	])('compares the %s of an existing share', (_, saved, user, server, hidden) => {
		const remote = (user: string, server: string) => ({ ...alias, value: { shareType: ShareType.Remote, shareWith: `${user}@${server}`, user, server } })
		const input = buildInput(true)
		input.shares = [savedShare(remote('a', saved))]
		expect(input.filterOutExistingShares([remote(user, server)])).toHaveLength(hidden ? 0 : 1)
	})

	it('hides a recommendation without a resolved destination by its address', () => {
		const input = buildInput(false)
		input.shares = [savedShare(alias)]
		const value = { shareType: ShareType.Remote, shareWith: 'alias@other.example' }
		expect(input.filterOutExistingShares([{ value }])).toEqual([])
	})
})
