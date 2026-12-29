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

/** Positions to each side that a value is spread over, as the standard deviation */
const SMOOTHING = 3

const monthOf = (date) => new Date(date * 1000).toISOString().slice(0, 7)

/**
 * How many photos were taken in the month of the photo at each position, compared to the busiest month.
 *
 * @param {Array<number>} positions in even steps
 * @return {Array<number>} from 0 to 1, smoothed
 */
export function activityAt(layout, positions) {
	if (!layout.sections.length) {
		return []
	}
	const months = new Map()
	for (const { photos } of layout.sections) {
		for (const { date } of photos) {
			const month = monthOf(date)
			months.set(month, (months.get(month) ?? 0) + 1)
		}
	}
	const most = Math.max(...months.values())
	const values = positions.map((y) => {
		const { section, index } = photoAt(layout, y)
		// The root keeps quiet months visible next to very busy ones
		return Math.sqrt(months.get(monthOf(layout.sections[section].photos[index].date)) / most)
	})
	return values.map((_, i) => {
		let sum = 0
		let total = 0
		values.forEach((value, j) => {
			const weight = Math.exp(-(((i - j) / SMOOTHING) ** 2) / 2)
			sum += weight * value
			total += weight
		})
		return sum / total
	})
}

/**
 * A smooth line from the top to the bottom as an SVG path.
 *
 * @param {Array<number>} values from 0 at the right edge to 1 at the left edge
 */
export function curveOf(values, width, top, bottom) {
	if (values.length < 2) {
		return ''
	}
	const round = (number) => Math.round(number * 10) / 10
	const x = (i) => round(width * (1 - values[i]))
	const y = (i) => round(top + (bottom - top) * i / (values.length - 1))
	let path = `M${x(0)} ${y(0)}`
	// Bends at each point and passes through the middle between two, so there are no corners
	for (let i = 1; i < values.length - 1; i++) {
		path += `Q${x(i)} ${y(i)} ${round((x(i) + x(i + 1)) / 2)} ${round((y(i) + y(i + 1)) / 2)}`
	}
	return path + `L${x(values.length - 1)} ${y(values.length - 1)}`
}
