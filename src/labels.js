import { mdiFlagOutline, mdiPaletteOutline, mdiStarOutline } from '@mdi/js'

/** digiKam's labels, the index is the value stored in the photo */
export const LABELS = {
	rating: { title: 'Rating', icon: mdiStarOutline, values: [null, '★', '★★', '★★★', '★★★★', '★★★★★'] },
	color: { title: 'Color label', icon: mdiPaletteOutline, values: [null, 'Red', 'Orange', 'Yellow', 'Green', 'Blue', 'Magenta', 'Gray', 'Black', 'White'] },
	pick: { title: 'Pick label', icon: mdiFlagOutline, values: [null, 'Rejected', 'Pending', 'Accepted'] },
}
export const COLORS = [null, '#e33', '#f80', '#fc0', '#3a3', '#36d', '#c3c', '#888', '#000', '#fff']

export const displayName = (name) => name || 'Unnamed'
export const personHash = (name) => '#person/' + encodeURIComponent(name)
