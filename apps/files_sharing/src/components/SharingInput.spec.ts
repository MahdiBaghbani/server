/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { ShareType } from '@nextcloud/sharing'
import { cleanup, fireEvent, render, screen } from '@testing-library/vue'
import { afterEach, describe, expect, it, vi } from 'vitest'
import SharingInput from './SharingInput.vue'

vi.mock('@nextcloud/auth', async (importOriginal) => ({
	...await importOriginal(),
	getCurrentUser: () => ({ uid: 'alice' }),
}))

vi.mock('@nextcloud/capabilities', () => ({
	getCapabilities: () => ({ files_sharing: { sharee: {}, public: { enabled: true } } }),
}))

vi.mock('../services/ConfigService.ts', () => ({
	default: class {
		defaultPermissions = 31
		minSearchStringLength = 0
	},
}))

window.t = t
window.OCA.Sharing = { ShareSearch: { state: { results: [] } } }

const remoteBobs = ['bob1@remote.example', 'bob2@remote.example'].map((shareWith) => ({
	name: 'Bob',
	value: { shareType: ShareType.Remote, shareWith, server: 'remote.example' },
}))
const distinctBobs = [
	expect.stringMatching(/Bob.*bob1@remote\.example/),
	expect.stringMatching(/Bob.*bob2@remote\.example/),
]

/**
 * Render the input and wait for its opened dropdown.
 *
 * @param isExternal Whether to search for external recipients
 * @param sharees The API result
 * @param expected The dropdown content to wait for
 * @param search The search query, recommendations are shown without
 */
async function renderDropdown(isExternal: boolean, sharees: object, expected: string, search = '') {
	vi.spyOn(axios, 'get').mockResolvedValue({ data: { ocs: { data: { exact: {}, ...sharees } } } })
	const { emitted } = render(SharingInput, {
		props: { shares: [], linkShares: [], fileInfo: { type: 'dir' }, canReshare: true, isExternal },
		global: { mocks: { t } },
	})
	const input = screen.getByRole('combobox')
	await fireEvent.keyDown(input, { keyCode: 40 })
	await fireEvent.update(input, search)

	await vi.waitFor(() => {
		const dropdown = screen.getByRole('listbox')
		expect(dropdown).toHaveTextContent(expected)
		// NcSelect positions the dropdown asynchronously and must not be unmounted before
		expect(dropdown.style.left).not.toBe('')
	})

	const options = screen.queryAllByRole('option')
	return { emitted, input, options, texts: options.map((option) => option.textContent) }
}

afterEach(() => {
	cleanup()
	vi.restoreAllMocks()
})

describe('SharingInput', () => {
	it('labels users and groups and selects the clicked one', async () => {
		const { emitted, options, texts } = await renderDropdown(false, {
			users: [{ label: 'Bob', value: { shareType: ShareType.User, shareWith: 'bob' } }],
			groups: [{ label: 'Builders', value: { shareType: ShareType.Group, shareWith: 'builders' } }],
		}, 'Builders', 'b')
		expect(texts).toEqual([expect.stringContaining('Bob'), expect.stringContaining('Builders')])

		await fireEvent.click(options[1]!)
		expect(emitted('open-sharing-details')).toMatchObject([[{ share: { shareWith: 'builders', type: ShareType.Group } }]])
	})

	it('distinguishes remote users with the same name on the same server', async () => {
		const { emitted, input, texts } = await renderDropdown(true, { remotes: remoteBobs }, 'bob2@remote.example', 'bob')
		expect(texts).toEqual(distinctBobs)

		// The first option is already highlighted
		await fireEvent.keyDown(input, { keyCode: 40 })
		await fireEvent.keyDown(input, { keyCode: 13 })
		expect(emitted('open-sharing-details')).toMatchObject([[{ share: { shareWith: 'bob2@remote.example', type: ShareType.Remote } }]])
	})

	it('distinguishes remote users with the same name and address on different servers', async () => {
		const address = 'A@issuer.example/realm@cloud.example'
		const { texts } = await renderDropdown(true, {
			remotes: [
				[address, 'issuer.example/realm@cloud.example'],
				[address, 'cloud.example'],
				['B@cloud.example', 'cloud.example'],
			].map(([shareWith, server]) => ({ name: 'Bob', value: { shareType: ShareType.Remote, shareWith, server } })),
		}, 'B@cloud.example', 'bob')
		expect(texts).toEqual([
			expect.stringContaining(`on issuer.example/realm@cloud.example (${address})`),
			expect.stringContaining(`on cloud.example (${address})`),
			expect.stringMatching(/Bob(?!.*on cloud\.example).*B@cloud\.example/),
		])
	})

	it('distinguishes a contact with several emails from a remote user with the same name', async () => {
		const { emitted, options, texts } = await renderDropdown(false, {
			users: [{
				label: 'Bob',
				value: { shareType: ShareType.User, shareWith: 'builder1' },
				shareWithDisplayNameUnique: ['bob@work.example', 'bob@home.example'],
			}],
			remotes: [{ ...remoteBobs[0], shareWithDisplayNameUnique: ['bob@work.example'] }],
		}, 'bob1@remote.example', 'bob')
		expect(texts).toEqual([expect.stringMatching(/Bob.*builder1/), distinctBobs[0]])

		await fireEvent.click(options[0]!)
		expect(emitted('open-sharing-details')).toMatchObject([[{ share: { shareWith: 'builder1', type: ShareType.User } }]])
	})

	it('shows the server of a remote user with a unique name', async () => {
		const { texts } = await renderDropdown(true, { remotes: [remoteBobs[0]] }, 'on remote.example', 'bob')
		expect(texts).toEqual([expect.stringMatching(/Bob.*on remote\.example/)])
	})

	it('distinguishes recommended remote users with the same name', async () => {
		const { texts } = await renderDropdown(false, { exact: { remotes: remoteBobs } }, 'bob2@remote.example')
		expect(texts).toEqual(distinctBobs)
	})

	it('shows the empty state when nothing was found', async () => {
		const { texts } = await renderDropdown(true, {}, 'No elements found.', 'nobody')
		expect(texts).toEqual([])
	})
})
