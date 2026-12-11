// Alert sounds for the kitchen board and the rider app (no audio files: tones made with Web Audio).
//
// Browsers keep a page silent until the person has tapped or pressed a key on it. The sound
// unlocks itself on the first tap or key press anywhere on the page, and state() reports
// 'blocked' until then, so the page can show a "Turn on sound" button. An installed app or a
// site used often may be allowed to play at once.

const AudioContextType = window.AudioContext || window.webkitAudioContext;

// [frequency Hz, start s, length s]
const PATTERNS = {
  // Short rising two-tone (rider: new delivery assigned).
  chime: { volume: 0.12, notes: [[740, 0, 0.14], [880, 0.12, 0.24]] },
  // "Ding-dong" three times: hard to miss in a busy kitchen (new order).
  newOrder: {
    volume: 0.28,
    notes: [0, 0.9, 1.8].flatMap((at) => [[988, at, 0.32], [740, at + 0.3, 0.5]]),
  },
  // One "ding-dong" (an order is still waiting).
  reminder: { volume: 0.22, notes: [[988, 0, 0.32], [740, 0.3, 0.5]] },
};

/**
 * @param {{ storageKey: string, onChange?: (state: 'on'|'muted'|'blocked'|'unsupported') => void }} options
 *   storageKey: where the mute choice is remembered on this device.
 *   onChange: called whenever state() may have changed, to update the page.
 */
export function createAlertSound({ storageKey, onChange = () => {} }) {
  let muted = false;
  try {
    muted = window.localStorage.getItem(storageKey) === 'true';
  } catch {
    muted = false;
  }
  let context = null;
  let unlockedAt = 0;

  const state = () => {
    if (!AudioContextType) return 'unsupported';
    if (muted) return 'muted';
    return context?.state === 'running' ? 'on' : 'blocked';
  };
  const notify = () => onChange(state());

  const getContext = () => {
    if (!AudioContextType) return null;
    if (!context) {
      try {
        context = new AudioContextType();
        context.addEventListener?.('statechange', notify);
      } catch {
        context = null;
      }
    }
    return context;
  };

  /** Starts audio if the browser allows it now (call from a tap or key press). */
  const unlock = () => {
    const audio = getContext();
    if (audio?.state === 'suspended') {
      audio.resume().then(() => {
        if (audio.state === 'running') unlockedAt = Date.now();
        notify();
      }, notify);
    } else {
      notify();
    }
  };

  /**
   * True right after a tap turned sound on. A tap on a "Turn on sound" button unlocks audio on
   * press, before its click arrives: the click must not then count as "mute".
   */
  const justUnlocked = () => Date.now() - unlockedAt < 1500;

  /** Plays a pattern ('chime', 'newOrder' or 'reminder'). Returns false when nothing could play. */
  const play = (name = 'chime') => {
    if (muted) return false;
    const audio = getContext();
    // While blocked, scheduled tones would all play at once when sound is turned on: skip them.
    if (!audio || audio.state !== 'running') {
      notify();
      return false;
    }
    const pattern = PATTERNS[name] || PATTERNS.chime;
    try {
      const start = audio.currentTime + 0.02;
      pattern.notes.forEach(([frequency, offset, length]) => {
        const oscillator = audio.createOscillator();
        const gain = audio.createGain();
        oscillator.type = 'sine';
        oscillator.frequency.setValueAtTime(frequency, start + offset);
        gain.gain.setValueAtTime(0.0001, start + offset);
        gain.gain.exponentialRampToValueAtTime(pattern.volume, start + offset + 0.02);
        gain.gain.exponentialRampToValueAtTime(0.0001, start + offset + length);
        oscillator.connect(gain);
        gain.connect(audio.destination);
        oscillator.start(start + offset);
        oscillator.stop(start + offset + length + 0.02);
      });
      return true;
    } catch (error) {
      console.warn('Alert sound could not play.', error);
      return false;
    }
  };

  /** Mutes or unmutes, remembered on this device. Returns false if the choice couldn't be saved. */
  const setMuted = (value) => {
    muted = Boolean(value);
    let saved = true;
    try {
      window.localStorage.setItem(storageKey, String(muted));
    } catch {
      saved = false;
    }
    if (!muted) unlock();
    else notify();
    return saved;
  };

  // Unlock on the first tap or key press anywhere (capture: before the page's own handlers).
  const gestures = ['pointerdown', 'keydown', 'touchstart'];
  const onGesture = () => {
    unlock();
    if (context?.state === 'running') gestures.forEach((type) => document.removeEventListener(type, onGesture, true));
  };
  gestures.forEach((type) => document.addEventListener(type, onGesture, { capture: true, passive: true }));
  getContext();

  return { play, unlock, state, setMuted, justUnlocked, isMuted: () => muted };
}
