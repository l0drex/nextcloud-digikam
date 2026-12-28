<template>
	<NcAppSettingsDialog v-model:open="open" name="Metadata settings" show-navigation>
		<NcAppSettingsSection id="folder" name="Folder">
			<template #icon>
				<NcIconSvgWrapper :path="mdiFolderOutline" />
			</template>
			<NcNoteCard v-if="error" type="error" :text="error" />
			<NcFormBox v-if="settings">
				<NcFormBoxButton :label="settings.folder || 'No folder chosen'" description="Choose another folder" :disabled="saving" @click="chooseFolder">
					<template #icon>
						<NcIconSvgWrapper :path="mdiFolderOpenOutline" />
					</template>
				</NcFormBoxButton>
				<NcFormBoxButton v-if="settings.folder" label="Turn off the sync" :disabled="saving" @click="save({ folder: '' })">
					<template #icon>
						<NcIconSvgWrapper :path="mdiSyncOff" />
					</template>
				</NcFormBoxButton>
			</NcFormBox>
			<p>For a group folder, only one member needs to choose it. All members then see the metadata of its files.</p>
			<p>The app only reads your files. To change metadata, use the program that wrote it, such as digiKam or LibreOffice.</p>
			<p>Tags of the top level become Nextcloud tags. Their names are visible to all users of this Nextcloud, even if they cannot see the files. Nested tags are only shown here.</p>
		</NcAppSettingsSection>
		<NcAppSettingsSection id="favorites" name="Favorites">
			<template #icon>
				<NcIconSvgWrapper :path="mdiStarOutline" />
			</template>
			<NcFormBox v-if="settings">
				<NcFormBoxSwitch
					:model-value="settings.favorites"
					label="Add files with 5 stars to my favorites"
					description="Only for you, also in shared folders that someone else has set up. Favorites you add yourself are kept. The Photos app only lists them if this folder is one of the media folders in its own settings."
					:disabled="saving"
					@update:model-value="save({ favorites: $event })" />
			</NcFormBox>
		</NcAppSettingsSection>
		<NcAppSettingsSection id="photos" name="Photos app">
			<template #icon>
				<NcIconSvgWrapper :path="mdiImageMultipleOutline" />
			</template>
			<NcFormBox v-if="settings">
				<NcFormBoxSwitch
					:model-value="settings.photosApp"
					label="Show people in the Photos app"
					:description="PHOTOS_HINTS[settings.photosAppProblem]"
					:disabled="saving"
					@update:model-value="save({ photosApp: $event })" />
			</NcFormBox>
		</NcAppSettingsSection>
		<NcAppSettingsSection id="sync" name="Sync">
			<template #icon>
				<NcIconSvgWrapper :path="mdiSync" />
			</template>
			<template v-if="settings">
				<p>{{ settings.status.synced }} files synced, {{ settings.status.queued }} waiting, {{ settings.status.failed }} with problems</p>
				<NcNoteCard v-if="scheduled" type="success" text="The sync starts with the next background job." />
				<NcButton v-if="settings.folder" :disabled="saving" @click="sync">
					Sync now
				</NcButton>
				<ul v-if="settings.status.errors.length">
					<li v-for="{ fileId, message } in settings.status.errors" :key="fileId">
						<a :href="fileUrl(fileId)">File {{ fileId }}</a>: {{ message }}
					</li>
				</ul>
			</template>
		</NcAppSettingsSection>
	</NcAppSettingsDialog>
</template>

<script setup>
import { mdiFolderOpenOutline, mdiFolderOutline, mdiImageMultipleOutline, mdiStarOutline, mdiSync, mdiSyncOff } from '@mdi/js'
import { ref, watch } from 'vue'
import NcAppSettingsDialog from '@nextcloud/vue/components/NcAppSettingsDialog'
import NcAppSettingsSection from '@nextcloud/vue/components/NcAppSettingsSection'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcFormBox from '@nextcloud/vue/components/NcFormBox'
import NcFormBoxButton from '@nextcloud/vue/components/NcFormBoxButton'
import NcFormBoxSwitch from '@nextcloud/vue/components/NcFormBoxSwitch'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { fileUrl, getSettings, saveSettings, startSync } from './api.js'

const PHOTOS_HINTS = {
	'': 'Everyone who can access the photos sees the people there too. New people can take a few minutes to appear.',
	'not-installed': 'This needs the Recognize app. It only has to be enabled, its face recognition can stay off.',
	'recognition-on': 'This is paused because face recognition is on in the Recognize app. Otherwise faces would appear twice.',
}

const open = defineModel('open', { type: Boolean, required: true })
const settings = ref(null)
const error = ref('')
const saving = ref(false)
const scheduled = ref(false)

async function run(action) {
	saving.value = true
	error.value = ''
	try {
		await action()
	} catch (e) {
		error.value = e.message
	} finally {
		saving.value = false
	}
}

const save = (changes) => run(async () => {
	const { folder, photosApp, favorites } = { ...settings.value, ...changes }
	const changed = folder !== settings.value.folder
	settings.value = await saveSettings(folder, photosApp, favorites)
	scheduled.value = changed && folder !== ''
})

const sync = () => run(async () => {
	await startSync()
	scheduled.value = true
})

async function chooseFolder() {
	const { getFilePickerBuilder } = await import('@nextcloud/dialogs')
	let folder
	try {
		folder = await getFilePickerBuilder('Choose a folder')
			.allowDirectories()
			.setMimeTypeFilter(['httpd/unix-directory'])
			.startAt(settings.value.folder || '/')
			.addButton({ label: 'Choose', variant: 'primary', callback: () => {} })
			.build()
			.pick()
	} catch {
		// Closed without choosing
		return
	}
	if (folder === '/') {
		error.value = 'Choose a folder inside your files, not all of them.'
		return
	}
	await save({ folder })
}

watch(open, (isOpen) => {
	if (isOpen) {
		scheduled.value = false
		run(async () => { settings.value = await getSettings() })
	}
})
</script>
