import assert from 'node:assert/strict'
import test from 'node:test'
import { activityAt, curveOf, layoutOf, photoAt, positionOf, visibleSections, yearMarks } from '../../src/timeline.js'

const day = (year, month = 1) => Date.UTC(year, month - 1, 1) / 1000
const photos = (...dates) => dates.map((date, id) => ({ id, date }))
const same = (count, year) => photos(...Array(count).fill(day(year)))
/** Three columns of 150 pixels */
const WIDTH = 466

test('places sections below each other', () => {
	const layout = layoutOf([{ name: 'a', photos: same(4, 2024) }, { name: '', photos: same(3, 2023) }], WIDTH)
	assert.equal(layout.columns, 3)
	assert.equal(layout.rowHeight, 158)
	assert.deepEqual(layout.sections.map(({ top, gridTop, height }) => [top, gridTop, height]), [[0, 40, 348], [380, 380, 150]])
	assert.equal(layout.height, 530)
	assert.equal(layoutOf([], WIDTH).height, 0)
	assert.equal(layoutOf([{ name: '', photos: same(2, 2024) }], 100).columns, 1)
})

test('only returns photos in view', () => {
	const layout = layoutOf([{ name: '', photos: same(30, 2024) }, { name: 'b', photos: same(3, 2023) }], WIDTH)
	const [section, ...others] = visibleSections(layout, 320, 480)
	assert.equal(others.length, 0)
	assert.deepEqual(section.photos.map(({ id }) => id), [6, 7, 8, 9, 10, 11])
	assert.equal(section.offset, 316)
	assert.equal(visibleSections(layout, -500, 5000).flatMap(({ photos }) => photos).length, 33)
	assert.equal(visibleSections(layout, 9000, 9500).length, 0)
})

test('finds the photo at a position and back', () => {
	const layout = layoutOf([{ name: 'a', photos: same(7, 2024) }, { name: 'b', photos: same(3, 2023) }], WIDTH)
	assert.deepEqual(photoAt(layout, -100), { section: 0, index: 0 })
	assert.deepEqual(photoAt(layout, 200), { section: 0, index: 3 })
	assert.deepEqual(photoAt(layout, 1e6), { section: 1, index: 0 })
	assert.equal(positionOf(layout, { section: 0, index: 3 }), 198)
	assert.equal(positionOf(layout, { section: 1, index: 0 }), layout.sections[1].top)
	// With other columns, the photo is in another row
	assert.equal(positionOf({ ...layout, columns: 1 }, { section: 0, index: 3 }), 514)
})

test('marks the years', () => {
	const years = (sections) => yearMarks(layoutOf(sections, WIDTH)).map(({ year }) => year)
	assert.deepEqual(years([{ name: '', photos: photos(...[2024, 2024, 2024, 2024, 2023, 2023, 2021].map((year) => day(year))) }]), [2024, 2021])
	// Folders count with their latest photo
	assert.deepEqual(years([
		{ name: 'a', photos: photos(day(2019), day(2024)) },
		{ name: 'b', photos: photos(day(2024)) },
		{ name: 'c', photos: photos(day(2022, 12)) },
	]), [2024, 2022])
	assert.deepEqual(years([]), [])
})

test('busy months stand out', () => {
	const layout = layoutOf([{ name: '', photos: [...same(60, 2024), ...same(15, 2023)] }], WIDTH)
	const values = activityAt(layout, Array.from({ length: 11 }, (_, i) => i / 10 * layout.height))
	assert.ok(values[0] > 0.9 && values.at(-1) < 0.85 && values.at(-1) > 0.5, values)
	assert.ok(values.every((value, i) => i === 0 || value <= values[i - 1] + 1e-9), values)
	assert.deepEqual(activityAt(layoutOf([], WIDTH), [0, 1]), [])
})

test('draws a smooth line', () => {
	assert.equal(curveOf([0, 1, 0.5], 40, 20, 120), 'M40 20Q0 70 10 95L20 120')
	assert.equal(curveOf([1], 40, 0, 100), '')
})
