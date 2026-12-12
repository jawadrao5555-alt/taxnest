import assert from 'node:assert/strict';

export async function verifyUrduTutorial(page, title, saveScreenshot) {
  const player = page.getByLabel(title, { exact: true }).and(page.locator('video'));
  await player.scrollIntoViewIfNeeded();
  await player.click({ trial: true, timeout: 5000 });
  const track = player.locator('track[kind="captions"][srclang="ur"]');
  assert.equal(await track.count(), 1, 'Expected an Urdu caption track');
  await player.evaluate(async video => {
    video.muted = true;
    video.textTracks[0].mode = 'showing';
    await video.play();
  }, undefined, { timeout: 10000 });
  const handle = await player.elementHandle();
  try {
    await page.waitForFunction(video =>
      !video.paused && video.currentTime >= 0.2 && video.videoWidth === 128 &&
      video.getVideoPlaybackQuality().totalVideoFrames > 0 &&
      video.textTracks[0].activeCues?.[0]?.text === 'یہ تربیتی ویڈیو ہے۔',
      handle, { timeout: 10000 });
    await saveScreenshot();
  } finally {
    await player.evaluate(video => video.pause());
    await handle.dispose();
  }
}
