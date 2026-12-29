import assert from 'node:assert/strict'
import test from 'node:test'
import { folderTree, foldersIn } from '../../src/folders.js'

const folder = (path, count) => ({ path, photos: Array(count).fill({}) })
const simple = (folders) => folders.map(({ name, count, children }) => children.length ? [name, count, simple(children)] : [name, count])

test('builds a tree in the order given', () => {
	const tree = folderTree([folder('Photos/2024/Trip', 2), folder('Photos/2023', 1), folder('Photos/2024', 3)])
	assert.deepEqual(simple(tree), [['2024', 5, [['Trip', 2]]], ['2023', 1]])
	assert.equal(tree[0].children[0].path, 'Photos/2024/Trip')
})

test('keeps a top folder that contains photos itself', () => {
	assert.deepEqual(simple(folderTree([folder('Photos', 1), folder('Photos/a', 2)])), [['Photos', 3, [['a', 2]]]])
	assert.deepEqual(simple(folderTree([folder('Photos', 1)])), [['Photos', 1]])
	assert.deepEqual(folderTree([folder('', 1)]), [])
	assert.deepEqual(folderTree([]), [])
})

test('selects a folder with those below it', () => {
	const folders = [folder('a', 1), folder('a/b', 1), folder('ab', 1)]
	assert.deepEqual(foldersIn(folders, 'a').map(({ path }) => path), ['a', 'a/b'])
	assert.equal(foldersIn(folders, ''), folders)
})
