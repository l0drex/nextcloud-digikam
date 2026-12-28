<template>
	<ul class="grid">
		<li v-for="person in people" :key="person.name">
			<a :href="personHash(person.name)">
				<FaceCrop :face="person.cover" />
				<strong>{{ displayName(person.name) }}</strong>
				<span>{{ person.count === 1 ? '1 photo' : `${person.count} photos` }}</span>
			</a>
		</li>
	</ul>
</template>

<script setup>
import FaceCrop from './FaceCrop.vue'
import { displayName, personHash } from './labels.js'

defineProps({ people: { type: Array, required: true } })
</script>

<style scoped>
.grid {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
	gap: 16px;
}

a {
	display: grid;
	gap: 4px;
}

strong {
	overflow-wrap: anywhere;
}

strong + span {
	color: var(--color-text-maxcontrast);
}
</style>
