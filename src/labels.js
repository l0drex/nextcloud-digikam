import { mdiFlagOutline, mdiPaletteOutline, mdiStarOutline } from '@mdi/js'

/** The index is the value stored in the file */
export const LABELS = {
	rating: { title: 'Rating', icon: mdiStarOutline, values: [null, '★', '★★', '★★★', '★★★★', '★★★★★'] },
	color: { title: 'Color label', icon: mdiPaletteOutline, values: [null, 'Red', 'Orange', 'Yellow', 'Green', 'Blue', 'Magenta', 'Gray', 'Black', 'White'] },
	pick: { title: 'Pick label', icon: mdiFlagOutline, values: [null, 'Rejected', 'Pending', 'Accepted'] },
}
export const COLORS = [null, '#e33', '#f80', '#fc0', '#3a3', '#36d', '#c3c', '#888', '#000', '#fff']

/** General fields, in the order they are shown */
export const DETAILS = {
	title: 'Title',
	description: 'Description',
	creators: 'Created by',
	created: 'Created',
	copyright: 'Copyright',
	camera: 'Camera',
	dimensions: 'Dimensions',
}

/** Files contain all kinds of dates, so show those that are not clear as they are */
export function formatDate(value) {
	const date = typeof value === 'string' && !/^\d{4}-\d\d-\d\dT\d\d:\d\d/.test(value) ? null : new Date(value)
	return date === null || isNaN(date) ? value : date.toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' })
}

export function formatSize(bytes) {
	const units = ['byte', 'kilobyte', 'megabyte', 'gigabyte', 'terabyte']
	const step = bytes < 1 ? 0 : Math.min(Math.floor(Math.log10(bytes) / 3), units.length - 1)
	return new Intl.NumberFormat(undefined, { style: 'unit', unit: units[step], maximumFractionDigits: 1 }).format(bytes / 1000 ** step)
}

export const displayName = (name) => name || 'Unnamed'
export const personHash = (name) => '#person/' + encodeURIComponent(name)
export const tagHash = (path) => '#tag/' + encodeURIComponent(path)
export const tagTitle = (path) => path.split('/').join(' / ')

/**
 * @param {Array<{path: string, count: number}>} tags parents before their children
 * @return {Array} the top level tags, each with its children
 */
export function tagTree(tags) {
	const top = []
	const byPath = new Map()
	for (const { path, count } of tags) {
		const end = path.lastIndexOf('/')
		const tag = { path, count, name: path.slice(end + 1), children: [] }
		byPath.set(path.toLowerCase(), tag)
		const siblings = byPath.get(path.slice(0, Math.max(end, 0)).toLowerCase())?.children ?? top
		siblings.push(tag)
	}
	return top
}
