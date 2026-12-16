/**
 * "What's new" for customers. One entry per git tag (v1.0.0, v1.1.0, ...), newest first.
 * When you tag a release, add an entry here in plain words: what a trader can now do.
 * No internal names, no tech terms.
 */
export type Release = { version: string; date: string; title: string; items: string[] }

export const RELEASES: Release[] = [
  {
    version: '1.6',
    date: '2026-12-16',
    title: 'See every post, and why',
    items: [
      'New Parsing log: see the posts from your channels that were not copied, and a simple reason for each one.',
      'When a post is skipped, we now tell you why in plain words and what you can do about it.',
      'You can hide chat, promo and result posts so you only see the signals that matter.',
      'We now catch more signals, like "BUYING", "SELLING", "Buy-Limit" and posts that only show arrows or emojis.',
      'Screenshots of Telegram or MetaTrader are read more cleanly.',
    ],
  },
  {
    version: '1.5',
    date: '2026-12-14',
    title: 'Clear logs of your signals and trades',
    items: [
      'New Signal log, Trade log and Position log pages, each on its own.',
      'Trades are grouped by day, with your total profit or loss for each day.',
      'Tap a signal to see the trades it opened, and tap a trade to go back to its signal.',
      'If your broker refuses to set a stop loss on MT4, we try again and alert you if the trade is still unprotected.',
      'Signals are read more accurately, including broker names like XAUUSDm and US30.cash.',
    ],
  },
  {
    version: '1.4',
    date: '2026-12-14',
    title: 'Simple plans for everyone',
    items: [
      'Prices are now in US dollars, with an estimate in your own currency.',
      'New Pro and Max plans. You can ask for early access from the Plan & billing page.',
      'PipStream now works the same wherever you are, with your country’s phone code filled in.',
      'Shorter, easier to read terms and privacy pages.',
    ],
  },
  {
    version: '1.3',
    date: '2026-12-14',
    title: 'Practise before you trade',
    items: [
      'New Sandbox: paste a signal and see exactly how PipStream would trade it.',
      'Practise with your own channel on a demo account, with no real money.',
      'Join the waiting list to have MetaTrader run for you, so your computer does not need to stay on.',
    ],
  },
  {
    version: '1.2',
    date: '2026-12-14',
    title: 'Safer sign-in and a fresh look',
    items: [
      'Sign in with Google.',
      'New Security page: turn on sign-in codes and see where your account is signed in.',
      'New Activity log: see everything PipStream did on your account.',
      'Send us feedback from any page.',
      'A health check on Home shows if everything is connected and working.',
      'A new PipStream logo and look.',
    ],
  },
  {
    version: '1.1',
    date: '2026-12-09',
    title: 'Signals posted as pictures',
    items: [
      'PipStream can now read signals that are posted as a picture or screenshot.',
      'If a picture is not clear enough, we hold it back instead of guessing.',
      '"Change TP3" now moves only your TP3 trade, not all of them.',
      'More markets: oil, DAX, FTSE, Nikkei and more currency pairs.',
    ],
  },
  {
    version: '1.0',
    date: '2026-12-07',
    title: 'PipStream is here',
    items: [
      'Copy signals from your Telegram channels into MetaTrader 4 or 5 automatically.',
      'Move your stop loss to break-even after TP1, and trail your stop as price moves.',
      'Pending orders are cancelled if the channel deletes the post.',
      'Skip a signal if price has already moved too far from the entry.',
      'Close all trades, or only winning trades, when your channel says so.',
      'Set your own daily limits to protect your account.',
      'A 1-minute setup video and a simple step-by-step guide.',
    ],
  },
]
