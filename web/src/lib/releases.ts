/**
 * "What's new" for customers. PipStream is in beta until the official launch: one entry per git tag (v0.1.0-beta, v0.2.0-beta, ...), newest first.
 * When you tag a release, add an entry here in plain words: what a trader can now do.
 * No internal names, no tech terms.
 */
export type Release = { version: string; date: string; title: string; items: string[] }

export const RELEASES: Release[] = [
  {
    version: '0.8',
    date: '2026-12-22',
    title: 'A simpler app',
    items: [
      'A clear Practice / Live switch on Home. Your trade size and limits stay the same when you switch.',
      'Home shows your live balance, open profit and today\'s result.',
      'Channel settings are in plain words, and all your logs are in Settings, under History.',
      'New strategy for a channel: bank half when the channel takes profit, and protect the rest at your entry price.',
    ],
  },
  {
    version: '0.7',
    date: '2026-12-16',
    title: 'See every post, and why',
    items: [
      'New Parsing log: posts that were not copied, and why.',
      'Hide chat and promo posts so you only see what matters.',
      'More signal styles and screenshots are read correctly.',
    ],
  },
  {
    version: '0.6',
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
    version: '0.5',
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
    version: '0.4',
    date: '2026-12-14',
    title: 'Practise before you trade',
    items: [
      'New Sandbox: paste a signal and see exactly how PipStream would trade it.',
      'Practise with your own channel on a demo account, with no real money.',
      'Join the waiting list to have MetaTrader run for you, so your computer does not need to stay on.',
    ],
  },
  {
    version: '0.3',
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
    version: '0.2',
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
    version: '0.1',
    date: '2026-12-07',
    title: 'The first beta',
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
