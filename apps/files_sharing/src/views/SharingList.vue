<!--
  - SPDX-FileCopyrightText: 2019 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<ul class="sharing-sharee-list" :aria-label="t('files_sharing', 'Shares')">
		<SharingEntry
			v-for="share in shares"
			:key="share.id"
			ref="entries"
			:file-info="fileInfo"
			:share="share"
			:is-unique="isUnique(share)"
			@open-sharing-details="openSharingDetails(share)" />
	</ul>
</template>

<script>
import { t } from '@nextcloud/l10n'
import { ShareType } from '@nextcloud/sharing'
import SharingEntry from '../components/SharingEntry.vue'
import ShareDetails from '../mixins/ShareDetails.js'

export default {
	name: 'SharingList',

	components: {
		SharingEntry,
	},

	mixins: [ShareDetails],

	props: {
		fileInfo: {
			type: Object,
			required: true,
		},

		shares: {
			type: Array,
			required: true,
		},
	},

	setup() {
		return {
			t,
		}
	},

	computed: {
		hasShares() {
			return this.shares.length === 0
		},

		isUnique() {
			return (share) => {
				// An address with several "@" does not tell where the user ends
				if (share.type === ShareType.Remote && share.shareWithUser && share.shareWith.split('@').length > 2) {
					return false
				}
				return [...this.shares].filter((item) => {
					return [ShareType.User, ShareType.Remote].includes(share.type) && share.shareWithDisplayName === item.shareWithDisplayName
				}).length <= 1
			}
		},
	},
}
</script>
