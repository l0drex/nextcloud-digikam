<template>
	<NcAppNavigationItem
		v-model:open="open"
		:name="tag.name"
		:href="tagHash(tag.path)"
		:active="current === tag.path"
		:allow-collapse="tag.children.length > 0">
		<template #icon>
			<NcIconSvgWrapper :path="tag.children.length ? mdiTagMultipleOutline : mdiTagOutline" />
		</template>
		<template #counter>
			<NcCounterBubble :count="tag.count" />
		</template>
		<template v-if="tag.children.length" #default>
			<TagItem v-for="child in tag.children" :key="child.path" :tag="child" :current="current" />
		</template>
	</NcAppNavigationItem>
</template>

<script setup>
import { mdiTagMultipleOutline, mdiTagOutline } from '@mdi/js'
import { ref, watch } from 'vue'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcCounterBubble from '@nextcloud/vue/components/NcCounterBubble'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { tagHash } from './labels.js'

const props = defineProps({
	tag: { type: Object, required: true },
	/** Path of the tag that is shown, '' if none is */
	current: { type: String, required: true },
})

const open = ref(false)
// Always show the current tag, also when it was opened from a photo
watch(() => props.current, (current) => {
	if (current.startsWith(props.tag.path + '/')) {
		open.value = true
	}
}, { immediate: true })
</script>
