/** Where photos are in a long list, so that only those in view have to be on the page. All sizes are in pixels. */

export const GAP = 8
const MIN_SIZE = 150
const HEADING = 40
const SPACE = 32

/**
 * @param {Array<{name: string, photos: Array<{date: number}>}>} sections those without a name have no heading
 * @param {number} width of the list
 */
export function layoutOf(sections, width) {
	const columns = Math.max(1, Math.floor((width + GAP) / (MIN_SIZE + GAP)))
	const rowHeight = (width - GAP * (columns - 1)) / columns + GAP
	let top = 0
	const placed = sections.map((section) => {
		const gridTop = top + (section.name ? HEADING : 0)
		const rows = Math.ceil(section.photos.length / columns)
		const height = gridTop - top + rows * rowHeight - GAP
		const result = { ...section, top, gridTop, rows, height }
		top += height + SPACE
		return result
	})
	return { columns, rowHeight, sections: placed, height: Math.max(0, top - SPACE) }
}

/** The sections between two positions with the photos there. The offset is the height of the rows left out before them. */
export function visibleSections({ columns, rowHeight, sections }, from, to) {
	return sections.filter(({ top, height }) => top + height > from && top < to).map((section) => {
		const row = (y) => Math.min(section.rows, Math.max(0, y))
		const first = row(Math.floor((from - section.gridTop) / rowHeight))
		const last = row(Math.ceil((to - section.gridTop) / rowHeight))
		return { ...section, photos: section.photos.slice(first * columns, last * columns), offset: first * rowHeight }
	})
}

/** @return {{section: number, index: number}} the first photo of the row at a position, or of the closest one */
export function photoAt({ columns, rowHeight, sections }, y) {
	const section = Math.max(0, sections.findLastIndex(({ top }) => top <= y))
	const { gridTop, rows } = sections[section]
	const row = Math.min(rows - 1, Math.max(0, Math.floor((y - gridTop) / rowHeight)))
	return { section, index: row * columns }
}

/** The opposite of photoAt(), also after the width has changed. Includes the heading of the first photo. */
export function positionOf({ columns, rowHeight, sections }, { section, index }) {
	const { top, gridTop } = sections[section]
	return index === 0 ? top : gridTop + Math.floor(index / columns) * rowHeight
}

const yearOf = (date) => new Date(date * 1000).getUTCFullYear()

/** @return {Array<{year: number, y: number}>} where another year starts */
export function yearMarks({ columns, rowHeight, sections }) {
	// Several folders are sorted by their latest photo, which is their last one
	const entries = sections.length > 1
		? sections.map(({ photos, top }) => ({ year: yearOf(photos.at(-1).date), y: top }))
		: sections.flatMap(({ photos, gridTop }) => photos
			.filter((_, index) => index % columns === 0)
			.map(({ date }, row) => ({ year: yearOf(date), y: gridTop + row * rowHeight })))
	return entries.filter(({ year }, index) => year !== entries[index - 1]?.year)
}
