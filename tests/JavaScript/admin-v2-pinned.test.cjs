const assert = require('node:assert/strict')
const fs = require('node:fs')
const path = require('node:path')
const test = require('node:test')

const ADMIN = path.join(__dirname, '../../frontend/src/admin')
const load = file => import(path.join(ADMIN, file))
const source = file => fs.readFileSync(path.join(ADMIN, file), 'utf8')

test('the bar stays only when the list keeps most of the page', async () => {
  const { canPin } = await load('pinned.js')
  assert.equal(canPin(247, 495), true)
  assert.equal(canPin(503, 645), false)
  assert.equal(canPin(0, 0), false)
})

test('the bar gives up what is scrolled, and no more than it can', async () => {
  const { foldAt } = await load('pinned.js')
  assert.deepEqual([-40, 0, 90, 215, 900].map(past => foldAt(past, 215)), [0, 0, 90, 215, 215])
  assert.equal(foldAt(300, 0), 0)
})

test('the strip gives up exactly what its parts give up', async () => {
  const { FOLDS, foldsOf } = await load('timeline.js')
  const parts = FOLDS.edge * 2 + FOLDS.gap + FOLDS.bars + FOLDS.days
  assert.equal(foldsOf(true, true), parts)
  assert.equal(foldsOf(true, false), parts + FOLDS.help)
  assert.equal(foldsOf(false, false), FOLDS.edge * 2)
  for (const part of Object.keys(FOLDS)) assert.match(source('Timeline.vue'), new RegExp(`less\\(\\d+, '${part}'\\)`), part)
})

test('every long list keeps its filters in sight', () => {
  for (const page of ['Accounts', 'ApiAccess', 'ApiPhones', 'Directories', 'DirectoryCheck', 'Folders', 'Logs', 'RecordActivity', 'Reports', 'Reviews', 'Rights', 'Settings', 'Trash', '../people/Now']) {
    assert.match(source(page + '.vue'), /<PinnedList[^]+<template #bar>/, page)
  }
  for (const page of ['Accounts', 'Logs', 'RecordActivity', 'Rights', 'Rows', 'Trash']) assert.match(source(page + '.vue'), /sticky top-\(--pinned/, page)
})
