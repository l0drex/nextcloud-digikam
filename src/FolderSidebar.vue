<template>
	<nav aria-label="Folders">
		<div class="header">
			<h2>Folders</h2>
			<NcButton variant="tertiary" aria-label="Hide folders" title="Hide folders" @click="$emit('close')">
				<template #icon>
					<NcIconSvgWrapper :path="mdiClose" />
				</template>
			</NcButton>
		</div>
		<ul>
			<NcAppNavigationItem name="All folders" href="#images" :active="current === ''">
				<template #icon>
					<NcIconSvgWrapper :path="mdiFolderMultipleOutline" />
				</template>
				<template #counter>
					<NcCounterBubble v-if="total" :count="total" />
				</template>
			</NcAppNavigationItem>
			<FolderItem v-for="folder in tree" :key="folder.path" :folder="folder" :current="current" />
		</ul>
	</nav>
</template>

<script setup>
import { mdiClose, mdiFolderMultipleOutline } from '@mdi/js'
import { computed } from 'vue'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCounterBubble from '@nextcloud/vue/components/NcCounterBubble'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import FolderItem from './FolderItem.vue'
import { folderTree } from './folders.js'

const props = defineProps({
	/** Array of { path, photos } */
	folders: { type: Array, required: true },
	/** Path of the folder that is shown, '' for all */
	current: { type: String, required: true },
})
defineEmits(['close'])

const tree = computed(() => folderTree(props.folders))
const total = computed(() => props.folders.reduce((sum, { photos }) => sum + photos.length, 0))
</script>

<style scoped>
nav {
	box-sizing: border-box;
	overflow: hidden auto;
	padding: 8px;
	border-inline-end: 1px solid var(--color-border);
	background: var(--color-main-background);
}

.header {
	display: flex;
	align-items: center;
	justify-content: space-between;
	min-height: var(--default-clickable-area);
	margin-block-end: 8px;
	/* Next to the button that toggles the navigation */
	padding-inline-start: 44px;
}

h2 {
	margin: 0;
	font-size: 18px;
}
</style>
