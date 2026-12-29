<template>
	<NcAppNavigationItem
		v-model:open="open"
		:name="folder.name"
		:title="folder.path"
		:href="folderHash(folder.path)"
		:active="current === folder.path"
		:allow-collapse="folder.children.length > 0">
		<template #icon>
			<NcIconSvgWrapper :path="mdiFolderOutline" />
		</template>
		<template #counter>
			<NcCounterBubble :count="folder.count" />
		</template>
		<template v-if="folder.children.length" #default>
			<FolderItem v-for="child in folder.children" :key="child.path" :folder="child" :current="current" />
		</template>
	</NcAppNavigationItem>
</template>

<script setup>
import { mdiFolderOutline } from '@mdi/js'
import { ref, watch } from 'vue'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcCounterBubble from '@nextcloud/vue/components/NcCounterBubble'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { folderHash } from './folders.js'

const props = defineProps({
	folder: { type: Object, required: true },
	/** Path of the folder that is shown, '' for all */
	current: { type: String, required: true },
})

const open = ref(false)
watch(() => props.current, (current) => {
	if (current.startsWith(props.folder.path + '/')) {
		open.value = true
	}
}, { immediate: true })
</script>
