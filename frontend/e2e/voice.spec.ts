import { test, expect, emptyDay, eveOf, removeBooked } from './fixtures'

/**
 * Real speech recognition needs a microphone and the browser's speech service, so the page gets a stand-in that
 * "hears" a fixed phrase. What is tested is LifeOS's part: consent, the text landing in the composer, nothing being
 * sent, and the account switch.
 */
test.beforeEach(async ({ page }) => {
  await page.addInitScript(() => {
    class FakeRecognition {
      lang = ''; continuous = false; interimResults = false; maxAlternatives = 1
      onresult: ((e: unknown) => void) | null = null; onerror: ((e: unknown) => void) | null = null; onend: (() => void) | null = null
      start() {
        (window as unknown as { lastSpeechLang: string }).lastSpeechLang = this.lang
        const phrase = this.lang.startsWith('ar') ? 'خطط أسبوعي' : 'plan my week around my meetings'
        setTimeout(() => this.onresult?.({ resultIndex: 0, results: [Object.assign([{ transcript: phrase.split(' ').slice(0, 2).join(' ') }], { isFinal: false })] }), 150)
        setTimeout(() => { this.onresult?.({ resultIndex: 0, results: [Object.assign([{ transcript: phrase }], { isFinal: true })] }); this.onend?.() }, 500)
      }
      stop() { this.onend?.() }
      abort() { this.onend?.() }
    }
    // Chromium has both the prefixed and the standard name; LifeOS prefers the standard one.
    Object.assign(window, { SpeechRecognition: FakeRecognition, webkitSpeechRecognition: FakeRecognition })
  })
})

test('dictation fills the Copilot message after consent and never sends by itself', async ({ page, setLanguage }) => {
  await setLanguage('en')
  await page.goto('/assistant')
  await page.evaluate(() => localStorage.removeItem('lifeos-voice-consent'))
  const mic = page.getByRole('button', { name: 'Dictate a message' })
  await mic.click()
  const dialog = page.locator('dialog.os-dialog', { hasText: 'Dictate with your browser?' })
  await expect(dialog).toContainText('LifeOS never receives or stores audio')
  await dialog.getByRole('button', { name: 'Allow and start' }).click()

  const composer = page.getByRole('textbox', { name: 'Message' })
  await expect(composer).toHaveValue('plan my week around my meetings')
  expect(await page.evaluate(() => (window as unknown as { lastSpeechLang: string }).lastSpeechLang)).toMatch(/^en-/)
  await expect(page.locator('.chat-turn')).toHaveCount(0)
  await expect(mic).toHaveAttribute('aria-pressed', 'false')

  // A second dictation adds to what is there, without asking again.
  await mic.click()
  await expect(composer).toHaveValue('plan my week around my meetings plan my week around my meetings')
  await expect(dialog).toHaveCount(0)
  await page.evaluate(() => localStorage.removeItem('lifeos-voice-consent'))
})

test('voice input can be switched off for the account in the AI Control Center (Arabic)', async ({ page, setLanguage }) => {
  await setLanguage('ar')
  try {
    await page.goto('/settings/ai')
    const toggle = page.getByRole('switch', { name: 'الإدخال الصوتي في المساعد' })
    await expect(toggle).toBeChecked()
    await page.locator('label.switch', { has: toggle }).click()
    await expect(toggle).not.toBeChecked()
    await page.goto('/assistant')
    await expect(page.getByRole('textbox', { name: 'الرسالة' })).toBeVisible()
    await expect(page.getByRole('button', { name: 'إملاء رسالة' })).toHaveCount(0)

    await page.goto('/settings/ai')
    await page.locator('label.switch', { has: page.getByRole('switch', { name: 'الإدخال الصوتي في المساعد' }) }).click()
    await expect(page.getByRole('switch', { name: 'الإدخال الصوتي في المساعد' })).toBeChecked()
    await page.goto('/assistant')
    await expect(page.getByRole('button', { name: 'إملاء رسالة' })).toBeVisible()
  } finally {
    await page.evaluate(async () => {
      const token = decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '')
      await fetch('/api/settings', { method: 'PUT', credentials: 'include', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': token }, body: JSON.stringify({ voice_input: true }) })
    })
    await setLanguage('en')
  }
})

test('"Add a task by voice" opens Quick add listening; the phrase sets the chips and nothing is saved until Add', async ({ page, setLanguage }) => {
  await page.addInitScript(() => {
    class SayTask {
      lang = ''; continuous = false; interimResults = false; maxAlternatives = 1
      onresult: ((e: unknown) => void) | null = null; onerror: ((e: unknown) => void) | null = null; onend: (() => void) | null = null
      start() { setTimeout(() => { this.onresult?.({ resultIndex: 0, results: [Object.assign([{ transcript: 'E2E voice task tomorrow urgent' }], { isFinal: true })] }); this.onend?.() }, 300) }
      stop() { this.onend?.() }
      abort() { this.onend?.() }
    }
    Object.assign(window, { SpeechRecognition: SayTask, webkitSpeechRecognition: SayTask })
    localStorage.setItem('lifeos-voice-consent', 'yes')
  })
  await setLanguage('en')
  const day = await emptyDay(page, 14)
  await eveOf(page, day)   // the app's "tomorrow" is this empty day, so the booking cannot meet the demo data
  await page.getByRole('banner').getByRole('button', { name: 'Add a task by voice' }).click()
  const sheet = page.getByRole('dialog', { name: 'Quick add' })
  await expect(sheet.getByRole('textbox', { name: 'Task' })).toHaveValue('E2E voice task tomorrow urgent')
  await expect(sheet.getByRole('radio', { name: 'Tomorrow' })).toHaveAttribute('aria-checked', 'true')
  await expect(sheet.getByRole('radio', { name: 'Urgent' })).toHaveAttribute('aria-checked', 'true')
  const saved = page.waitForResponse(r => r.url().endsWith('/api/tasks') && r.request().method() === 'POST')
  await sheet.getByRole('button', { name: 'Add task' }).click()
  const response = await saved
  expect(response.status()).toBe(201)
  const task = (await response.json()).data as { id: number; priority: string; due_at: string | null; schedule?: { starts_at: string } | null }
  expect(task.priority).toBe('urgent')
  // "tomorrow" said aloud is the day to DO it (a calendar session), never a deadline.
  expect(task.due_at).toBeNull()
  expect(task.schedule?.starts_at).toBeTruthy()
  await removeBooked(page, task.id)
})

test('dictating "next week" lights the date tile instead of changing nothing visible', async ({ page, setLanguage }) => {
  await page.addInitScript(() => {
    class SayNextWeek {
      lang = ''; continuous = false; interimResults = false; maxAlternatives = 1
      onresult: ((e: unknown) => void) | null = null; onerror: ((e: unknown) => void) | null = null; onend: (() => void) | null = null
      start() { setTimeout(() => { this.onresult?.({ resultIndex: 0, results: [Object.assign([{ transcript: 'E2E send the report next week' }], { isFinal: true })] }); this.onend?.() }, 300) }
      stop() { this.onend?.() }
      abort() { this.onend?.() }
    }
    Object.assign(window, { SpeechRecognition: SayNextWeek, webkitSpeechRecognition: SayNextWeek })
    localStorage.setItem('lifeos-voice-consent', 'yes')
  })
  // "Next week" is the coming Monday: on a Sunday that is tomorrow, and Quick add rightly lights the Tomorrow tile instead. The page clock
  // is pinned to noon (UTC) on the Wednesday of this week or the next, so the coming Monday is always a later day than tomorrow.
  const now = new Date()
  await page.clock.setFixedTime(new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth(), now.getUTCDate() + ((3 - now.getUTCDay() + 7) % 7), 12)))
  await setLanguage('en')
  await page.goto('/')
  await page.getByRole('banner').getByRole('button', { name: 'Add a task by voice' }).click()
  const sheet = page.getByRole('dialog', { name: 'Quick add' })
  await expect(sheet.getByRole('textbox', { name: 'Task' })).toHaveValue('E2E send the report next week')
  // The chosen day is shown on the date tile (it is set), and no other "When" tile claims to be selected. Nothing is saved.
  await expect(sheet.locator('.qa-pick.is-set')).toBeVisible()
  for (const name of ['Today', 'Tomorrow', 'Not scheduled']) await expect(sheet.getByRole('radio', { name })).toHaveAttribute('aria-checked', 'false')
})
