/* @ds-bundle: {"format":4,"namespace":"OlympiadeDeLAdresseDesignSystem_c81a89","components":[{"name":"BetSlip","sourcePath":"components/betting/BetSlip.jsx"},{"name":"DuelCard","sourcePath":"components/betting/DuelCard.jsx"},{"name":"OddsButton","sourcePath":"components/betting/OddsButton.jsx"},{"name":"Badge","sourcePath":"components/core/Badge.jsx"},{"name":"BalancePill","sourcePath":"components/core/BalancePill.jsx"},{"name":"Button","sourcePath":"components/core/Button.jsx"},{"name":"EventHeader","sourcePath":"components/core/EventHeader.jsx"},{"name":"EmptyState","sourcePath":"components/feedback/EmptyState.jsx"},{"name":"ScoreEntry","sourcePath":"components/forms/ScoreEntry.jsx"},{"name":"LeaderboardTable","sourcePath":"components/leaderboard/LeaderboardTable.jsx"},{"name":"LeaderboardTabs","sourcePath":"components/leaderboard/LeaderboardTabs.jsx"},{"name":"Countdown","sourcePath":"components/moment/Countdown.jsx"},{"name":"Podium","sourcePath":"components/moment/Podium.jsx"}],"sourceHashes":{"components/betting/BetSlip.jsx":"cb1b7b882036","components/betting/DuelCard.jsx":"5754c433dcc1","components/betting/OddsButton.jsx":"2e2c5650f8bb","components/core/Badge.jsx":"d827c5b4b4ee","components/core/BalancePill.jsx":"6db65ae1ef8c","components/core/Button.jsx":"8822f308f5f8","components/core/EventHeader.jsx":"5fa160d7d6d4","components/feedback/EmptyState.jsx":"a8264f3cbc20","components/forms/ScoreEntry.jsx":"48a881adedff","components/leaderboard/LeaderboardTable.jsx":"7cf5682ac2ad","components/leaderboard/LeaderboardTabs.jsx":"1e504a9c806a","components/moment/Countdown.jsx":"f5da13c63ec9","components/moment/Podium.jsx":"12a1d6204ddb","ui_kits/olympiade/AnnounceScreen.jsx":"a497bd45fd53","ui_kits/olympiade/BetPanelScreen.jsx":"09a80fb03e52","ui_kits/olympiade/CreateEventScreen.jsx":"e7df1473deb3","ui_kits/olympiade/DuelsScreen.jsx":"831e84ff8593","ui_kits/olympiade/LeaderboardsScreen.jsx":"d1aa79369fd1","ui_kits/olympiade/RevealScreen.jsx":"5e6f28d061d3","ui_kits/olympiade/ScoreEntryScreen.jsx":"8a0dcaf29696","ui_kits/olympiade/data.js":"23ae131145de"},"inlinedExternals":[],"unexposedExports":[]} */

(() => {

const __ds_ns = (window.OlympiadeDeLAdresseDesignSystem_c81a89 = window.OlympiadeDeLAdresseDesignSystem_c81a89 || {});

const __ds_scope = {};

(__ds_ns.__errors = __ds_ns.__errors || []);

// components/betting/BetSlip.jsx
try { (() => {
const {
  useMemo
} = React;
function BetSlip({
  pick,
  odds,
  balance,
  capPercent = 20,
  stake,
  onStakeChange,
  onConfirm
}) {
  const cap = useMemo(() => Math.floor(balance * (capPercent / 100)), [balance, capPercent]);
  const n = Number(stake) || 0;
  const overCap = n > cap;
  const payout = Math.ceil(n * (Number(String(odds).replace(',', '.')) || 1));
  return /*#__PURE__*/React.createElement("div", {
    style: {
      background: 'var(--surface)',
      border: '1px solid var(--line)',
      borderRadius: 'var(--radius-lg)',
      padding: 20,
      display: 'flex',
      flexDirection: 'column',
      gap: 14,
      fontFamily: 'var(--font-body)',
      boxShadow: 'var(--shadow-float)',
      maxWidth: 420
    }
  }, /*#__PURE__*/React.createElement("div", {
    style: {
      display: 'flex',
      justifyContent: 'space-between',
      alignItems: 'baseline'
    }
  }, /*#__PURE__*/React.createElement("div", null, /*#__PURE__*/React.createElement("div", {
    style: {
      fontSize: 12,
      color: 'var(--text-muted)',
      textTransform: 'uppercase',
      letterSpacing: '.08em'
    }
  }, "Tu paries sur"), /*#__PURE__*/React.createElement("div", {
    style: {
      fontSize: 19,
      fontWeight: 700
    }
  }, pick)), /*#__PURE__*/React.createElement("div", {
    className: "tnum",
    style: {
      fontFamily: 'var(--font-display)',
      fontSize: 26,
      color: 'var(--gold)'
    }
  }, odds)), /*#__PURE__*/React.createElement("label", {
    style: {
      display: 'flex',
      flexDirection: 'column',
      gap: 6
    }
  }, /*#__PURE__*/React.createElement("span", {
    style: {
      fontSize: 12,
      color: 'var(--text-muted)'
    }
  }, "Mise (jetons)"), /*#__PURE__*/React.createElement("input", {
    type: "number",
    inputMode: "numeric",
    value: stake,
    onChange: e => onStakeChange && onStakeChange(e.target.value),
    className: "tnum",
    style: {
      background: 'var(--surface-2)',
      border: `1px solid ${overCap ? 'var(--error)' : 'var(--line-strong)'}`,
      borderRadius: 'var(--radius-sm)',
      padding: '12px 14px',
      fontSize: 20,
      color: 'var(--text)',
      fontWeight: 700,
      outline: 'none'
    }
  })), /*#__PURE__*/React.createElement("div", {
    style: {
      display: 'flex',
      justifyContent: 'space-between',
      fontSize: 13,
      color: 'var(--text-muted)'
    }
  }, /*#__PURE__*/React.createElement("span", null, "Plafond (20% de ", balance, ")"), /*#__PURE__*/React.createElement("span", {
    className: "tnum",
    style: {
      color: overCap ? 'var(--error)' : 'var(--text)'
    }
  }, cap, " jetons")), overCap && /*#__PURE__*/React.createElement("div", {
    style: {
      background: 'var(--error-wash)',
      border: '1px solid rgba(239,67,96,.4)',
      color: 'var(--error)',
      borderRadius: 'var(--radius-sm)',
      padding: '8px 12px',
      fontSize: 13
    }
  }, "Mise plafonn\xE9e \xE0 ", cap, " jetons pour ce pari."), /*#__PURE__*/React.createElement("div", {
    style: {
      display: 'flex',
      justifyContent: 'space-between',
      alignItems: 'baseline',
      borderTop: '1px solid var(--line)',
      paddingTop: 12
    }
  }, /*#__PURE__*/React.createElement("span", {
    style: {
      fontSize: 13,
      color: 'var(--text-muted)'
    }
  }, "Gain potentiel"), /*#__PURE__*/React.createElement("span", {
    className: "tnum",
    style: {
      fontFamily: 'var(--font-display)',
      fontSize: 24,
      color: 'var(--jeton)'
    }
  }, n > 0 ? `${Math.min(payout, Math.ceil(cap * (Number(String(odds).replace(',', '.')) || 1)))} jetons` : '—')), /*#__PURE__*/React.createElement("button", {
    onClick: () => onConfirm && onConfirm(Math.min(n, cap)),
    disabled: n <= 0,
    style: {
      background: 'var(--gold)',
      color: '#181205',
      border: 'none',
      borderRadius: 'var(--radius-pill)',
      padding: '14px',
      fontSize: 16,
      fontWeight: 800,
      cursor: n > 0 ? 'pointer' : 'not-allowed',
      opacity: n > 0 ? 1 : .45
    }
  }, "Valider le pari"));
}
Object.assign(__ds_scope, { BetSlip });
})(); } catch (e) { __ds_ns.__errors.push({ path: "components/betting/BetSlip.jsx", error: String((e && e.message) || e) }); }

// components/betting/OddsButton.jsx
try { (() => {
function OddsButton({
  label,
  odds,
  trend,
  bettors,
  selected = false,
  disabled = false,
  onClick
}) {
  const trendColor = trend === 'up' ? 'var(--market-up)' : trend === 'down' ? 'var(--market-down)' : 'var(--gold)';
  return /*#__PURE__*/React.createElement("button", {
    onClick: disabled ? undefined : onClick,
    disabled: disabled,
    style: {
      position: 'relative',
      flex: 1,
      minWidth: 0,
      display: 'flex',
      flexDirection: 'column',
      alignItems: 'center',
      gap: 4,
      background: selected ? '#fff' : 'var(--surface-2)',
      border: selected ? '2px solid var(--gold)' : '1px solid var(--line)',
      borderRadius: 'var(--radius-sm)',
      padding: '10px 8px 11px',
      cursor: disabled ? 'not-allowed' : 'pointer',
      opacity: disabled ? .4 : 1,
      fontFamily: 'var(--font-body)'
    }
  }, bettors != null && /*#__PURE__*/React.createElement("span", {
    className: "tnum",
    style: {
      position: 'absolute',
      top: -9,
      right: 6,
      background: 'var(--error)',
      color: '#fff',
      fontSize: 10.5,
      fontWeight: 700,
      padding: '2px 6px',
      borderRadius: 'var(--radius-pill)',
      display: 'flex',
      alignItems: 'center',
      gap: 3
    }
  }, bettors), /*#__PURE__*/React.createElement("span", {
    style: {
      fontSize: 12,
      fontWeight: 600,
      color: selected ? '#3a3f4d' : 'var(--text-muted)',
      whiteSpace: 'nowrap',
      overflow: 'hidden',
      textOverflow: 'ellipsis',
      maxWidth: '100%'
    }
  }, label), /*#__PURE__*/React.createElement("span", {
    className: "tnum",
    style: {
      fontFamily: 'var(--font-display)',
      fontSize: 22,
      lineHeight: 1,
      color: selected ? trendColor : trendColor
    }
  }, odds));
}
Object.assign(__ds_scope, { OddsButton });
})(); } catch (e) { __ds_ns.__errors.push({ path: "components/betting/OddsButton.jsx", error: String((e && e.message) || e) }); }

// components/core/Badge.jsx
try { (() => {
const kinds = {
  live: {
    bg: 'var(--error-wash)',
    color: '#ff8fa3',
    dot: 'var(--error)'
  },
  upcoming: {
    bg: 'var(--surface-2)',
    color: 'var(--text-muted)',
    dot: null
  },
  closed: {
    bg: 'var(--surface-2)',
    color: 'var(--text-faint)',
    dot: null
  },
  gold: {
    bg: 'var(--gold-wash)',
    color: 'var(--gold)',
    dot: null
  },
  success: {
    bg: 'var(--success-wash)',
    color: 'var(--success)',
    dot: null
  }
};
function Badge({
  children,
  kind = 'upcoming'
}) {
  const k = kinds[kind] || kinds.upcoming;
  return /*#__PURE__*/React.createElement("span", {
    style: {
      display: 'inline-flex',
      alignItems: 'center',
      gap: 6,
      background: k.bg,
      color: k.color,
      fontSize: 11,
      fontWeight: 700,
      letterSpacing: '.1em',
      textTransform: 'uppercase',
      padding: '5px 10px',
      borderRadius: 'var(--radius-pill)',
      fontFamily: 'var(--font-body)'
    }
  }, k.dot && /*#__PURE__*/React.createElement("span", {
    style: {
      width: 6,
      height: 6,
      borderRadius: '50%',
      background: k.dot,
      animation: 'pulse 1.6s infinite'
    }
  }), children);
}
Object.assign(__ds_scope, { Badge });
})(); } catch (e) { __ds_ns.__errors.push({ path: "components/core/Badge.jsx", error: String((e && e.message) || e) }); }

// components/betting/DuelCard.jsx
try { (() => {
function DuelCard({
  game,
  round,
  status = 'upcoming',
  a,
  b,
  onPick
}) {
  return /*#__PURE__*/React.createElement("div", {
    style: {
      background: 'var(--surface)',
      border: '1px solid var(--line)',
      borderRadius: 'var(--radius-md)',
      padding: '14px 14px 12px',
      display: 'flex',
      flexDirection: 'column',
      gap: 10,
      fontFamily: 'var(--font-body)',
      boxShadow: 'var(--shadow-card)',
      minWidth: 0,
      width: '100%'
    }
  }, /*#__PURE__*/React.createElement("div", {
    style: {
      display: 'flex',
      alignItems: 'center',
      justifyContent: 'space-between',
      gap: 8,
      flexWrap: 'wrap'
    }
  }, /*#__PURE__*/React.createElement("span", {
    style: {
      fontSize: 13,
      fontWeight: 600,
      color: 'var(--text)',
      overflow: 'hidden',
      textOverflow: 'ellipsis',
      whiteSpace: 'nowrap',
      minWidth: 0,
      flex: '1 1 auto'
    }
  }, game), /*#__PURE__*/React.createElement("div", {
    style: {
      display: 'flex',
      gap: 6,
      flex: '0 0 auto',
      flexWrap: 'wrap',
      justifyContent: 'flex-end'
    }
  }, round && /*#__PURE__*/React.createElement(__ds_scope.Badge, {
    kind: "closed"
  }, round), /*#__PURE__*/React.createElement(__ds_scope.Badge, {
    kind: status === 'live' ? 'live' : status === 'closed' ? 'closed' : 'upcoming'
  }, status === 'live' ? 'En direct' : status === 'closed' ? 'Clos' : 'À venir'))), /*#__PURE__*/React.createElement("div", {
    style: {
      display: 'flex',
      gap: 8,
      minWidth: 0
    }
  }, /*#__PURE__*/React.createElement(__ds_scope.OddsButton, {
    label: a.label,
    odds: a.odds,
    trend: a.trend,
    bettors: a.bettors,
    selected: a.selected,
    disabled: status === 'closed',
    onClick: () => onPick && onPick('a')
  }), /*#__PURE__*/React.createElement(__ds_scope.OddsButton, {
    label: b.label,
    odds: b.odds,
    trend: b.trend,
    bettors: b.bettors,
    selected: b.selected,
    disabled: status === 'closed',
    onClick: () => onPick && onPick('b')
  })));
}
Object.assign(__ds_scope, { DuelCard });
})(); } catch (e) { __ds_ns.__errors.push({ path: "components/betting/DuelCard.jsx", error: String((e && e.message) || e) }); }

// components/core/BalancePill.jsx
try { (() => {
function BalancePill({
  amount,
  cap,
  size = 'md'
}) {
  const big = size === 'lg';
  return /*#__PURE__*/React.createElement("div", {
    className: "tnum",
    style: {
      display: 'inline-flex',
      alignItems: 'baseline',
      gap: 6,
      background: 'var(--jeton-wash)',
      border: '1px solid rgba(53,208,127,.35)',
      borderRadius: 'var(--radius-pill)',
      padding: big ? '10px 16px' : '7px 12px',
      fontFamily: 'var(--font-body)'
    }
  }, /*#__PURE__*/React.createElement("span", {
    style: {
      fontSize: big ? 22 : 15,
      fontWeight: 800,
      color: 'var(--jeton)'
    }
  }, amount), /*#__PURE__*/React.createElement("span", {
    style: {
      fontSize: big ? 12 : 10.5,
      color: 'var(--jeton)',
      opacity: .8,
      textTransform: 'uppercase',
      letterSpacing: '.06em'
    }
  }, "jetons"), cap != null && /*#__PURE__*/React.createElement("span", {
    style: {
      fontSize: 10.5,
      color: 'var(--text-faint)',
      marginLeft: 4
    }
  }, "\xB7 max ", cap, "/pari"));
}
Object.assign(__ds_scope, { BalancePill });
})(); } catch (e) { __ds_ns.__errors.push({ path: "components/core/BalancePill.jsx", error: String((e && e.message) || e) }); }

// components/core/Button.jsx
try { (() => {
const sizes = {
  sm: {
    padding: '8px 14px',
    fontSize: 13.5
  },
  md: {
    padding: '12px 18px',
    fontSize: 15
  },
  lg: {
    padding: '16px 22px',
    fontSize: 16.5
  }
};
const variants = {
  primary: {
    background: 'var(--gold)',
    color: '#181205',
    border: '1px solid var(--gold)'
  },
  secondary: {
    background: 'var(--surface-2)',
    color: 'var(--text)',
    border: '1px solid var(--line-strong)'
  },
  ghost: {
    background: 'transparent',
    color: 'var(--text)',
    border: '1px solid var(--line)'
  },
  danger: {
    background: 'var(--error)',
    color: '#fff',
    border: '1px solid var(--error)'
  },
  success: {
    background: 'var(--success)',
    color: '#06231d',
    border: '1px solid var(--success)'
  }
};
function Button({
  children,
  variant = 'primary',
  size = 'md',
  disabled = false,
  fullWidth = false,
  onClick
}) {
  const v = variants[variant] || variants.primary;
  const s = sizes[size] || sizes.md;
  return /*#__PURE__*/React.createElement("button", {
    onClick: disabled ? undefined : onClick,
    disabled: disabled,
    style: {
      ...v,
      ...s,
      width: fullWidth ? '100%' : undefined,
      fontFamily: 'var(--font-body)',
      fontWeight: 700,
      borderRadius: 'var(--radius-pill)',
      cursor: disabled ? 'not-allowed' : 'pointer',
      opacity: disabled ? 0.45 : 1,
      letterSpacing: '.01em',
      transition: 'transform var(--dur-fast) var(--ease-out), filter var(--dur-fast)'
    },
    onMouseDown: e => {
      if (!disabled) e.currentTarget.style.transform = 'scale(.97)';
    },
    onMouseUp: e => {
      e.currentTarget.style.transform = 'scale(1)';
    },
    onMouseLeave: e => {
      e.currentTarget.style.transform = 'scale(1)';
    }
  }, children);
}
Object.assign(__ds_scope, { Button });
})(); } catch (e) { __ds_ns.__errors.push({ path: "components/core/Button.jsx", error: String((e && e.message) || e) }); }

// components/core/EventHeader.jsx
try { (() => {
function EventHeader({
  eventName,
  eventTagline,
  size = 'md',
  onSwitchEvent
}) {
  const big = size === 'lg';
  return /*#__PURE__*/React.createElement("div", {
    style: {
      display: 'flex',
      flexDirection: 'column',
      gap: 6,
      fontFamily: 'var(--font-body)'
    }
  }, /*#__PURE__*/React.createElement("button", {
    onClick: onSwitchEvent,
    style: {
      display: 'inline-flex',
      alignItems: 'center',
      gap: 5,
      alignSelf: 'flex-start',
      background: 'none',
      border: 'none',
      padding: 0,
      cursor: onSwitchEvent ? 'pointer' : 'default',
      color: 'var(--text-muted)',
      fontSize: 11,
      fontWeight: 700,
      letterSpacing: '.14em',
      textTransform: 'uppercase'
    }
  }, "BetClash", onSwitchEvent && /*#__PURE__*/React.createElement("span", {
    style: {
      fontSize: 10,
      opacity: .7
    }
  }, "\u25BE")), /*#__PURE__*/React.createElement("div", {
    style: {
      fontFamily: 'var(--font-display)',
      color: 'var(--gold)',
      textTransform: 'uppercase',
      fontSize: big ? 32 : 22,
      lineHeight: 1.02
    }
  }, eventName), eventTagline && /*#__PURE__*/React.createElement("div", {
    style: {
      fontSize: 12.5,
      color: 'var(--text-muted)'
    }
  }, eventTagline));
}
Object.assign(__ds_scope, { EventHeader });
})(); } catch (e) { __ds_ns.__errors.push({ path: "components/core/EventHeader.jsx", error: String((e && e.message) || e) }); }

// components/feedback/EmptyState.jsx
try { (() => {
function EmptyState({
  icon,
  title,
  subtitle
}) {
  return /*#__PURE__*/React.createElement("div", {
    style: {
      display: 'flex',
      flexDirection: 'column',
      alignItems: 'center',
      gap: 8,
      textAlign: 'center',
      padding: '40px 24px',
      color: 'var(--text-muted)',
      fontFamily: 'var(--font-body)'
    }
  }, icon && /*#__PURE__*/React.createElement("div", {
    style: {
      fontSize: 28,
      opacity: .6
    }
  }, icon), /*#__PURE__*/React.createElement("div", {
    style: {
      fontSize: 16,
      fontWeight: 700,
      color: 'var(--text)'
    }
  }, title), subtitle && /*#__PURE__*/React.createElement("div", {
    style: {
      fontSize: 13.5,
      maxWidth: 320,
      textWrap: 'pretty'
    }
  }, subtitle));
}
Object.assign(__ds_scope, { EmptyState });
})(); } catch (e) { __ds_ns.__errors.push({ path: "components/feedback/EmptyState.jsx", error: String((e && e.message) || e) }); }

// components/forms/ScoreEntry.jsx
try { (() => {
function ScoreEntry({
  playerA,
  playerB,
  sets,
  onSetChange,
  winTarget = 2
}) {
  const winsA = sets.filter(s => s.a > s.b).length;
  const winsB = sets.filter(s => s.b > s.a).length;
  return /*#__PURE__*/React.createElement("div", {
    style: {
      background: 'var(--surface)',
      border: '1px solid var(--line)',
      borderRadius: 'var(--radius-md)',
      padding: 20,
      display: 'flex',
      flexDirection: 'column',
      gap: 16,
      fontFamily: 'var(--font-body)',
      maxWidth: 420
    }
  }, /*#__PURE__*/React.createElement("div", {
    style: {
      display: 'grid',
      gridTemplateColumns: '1fr auto 1fr',
      alignItems: 'center',
      gap: 10
    }
  }, /*#__PURE__*/React.createElement("span", {
    style: {
      fontSize: 17,
      fontWeight: 700,
      textAlign: 'right'
    }
  }, playerA), /*#__PURE__*/React.createElement("span", {
    className: "tnum",
    style: {
      fontFamily: 'var(--font-display)',
      fontSize: 22,
      color: 'var(--gold)'
    }
  }, winsA, " \u2013 ", winsB), /*#__PURE__*/React.createElement("span", {
    style: {
      fontSize: 17,
      fontWeight: 700
    }
  }, playerB)), /*#__PURE__*/React.createElement("div", {
    style: {
      display: 'flex',
      flexDirection: 'column',
      gap: 8
    }
  }, sets.map((s, i) => /*#__PURE__*/React.createElement("div", {
    key: i,
    style: {
      display: 'grid',
      gridTemplateColumns: '1fr auto auto auto 1fr',
      alignItems: 'center',
      gap: 8
    }
  }, /*#__PURE__*/React.createElement("span", {
    style: {
      fontSize: 12,
      color: 'var(--text-muted)',
      textAlign: 'right'
    }
  }, "Manche ", i + 1), /*#__PURE__*/React.createElement("input", {
    type: "number",
    className: "tnum",
    value: s.a,
    onChange: e => onSetChange && onSetChange(i, 'a', e.target.value),
    style: {
      width: 48,
      textAlign: 'center',
      background: 'var(--surface-2)',
      border: '1px solid var(--line-strong)',
      borderRadius: 'var(--radius-sm)',
      color: 'var(--text)',
      padding: '8px 0',
      fontSize: 16,
      fontWeight: 700
    }
  }), /*#__PURE__*/React.createElement("span", {
    style: {
      color: 'var(--text-faint)'
    }
  }, "\u2013"), /*#__PURE__*/React.createElement("input", {
    type: "number",
    className: "tnum",
    value: s.b,
    onChange: e => onSetChange && onSetChange(i, 'b', e.target.value),
    style: {
      width: 48,
      textAlign: 'center',
      background: 'var(--surface-2)',
      border: '1px solid var(--line-strong)',
      borderRadius: 'var(--radius-sm)',
      color: 'var(--text)',
      padding: '8px 0',
      fontSize: 16,
      fontWeight: 700
    }
  }), /*#__PURE__*/React.createElement("span", null)))), /*#__PURE__*/React.createElement("div", {
    style: {
      fontSize: 12.5,
      color: 'var(--text-muted)'
    }
  }, "Premier \xE0 ", winTarget, " manches gagn\xE9es valide le duel."));
}
Object.assign(__ds_scope, { ScoreEntry });
})(); } catch (e) { __ds_ns.__errors.push({ path: "components/forms/ScoreEntry.jsx", error: String((e && e.message) || e) }); }

// components/leaderboard/LeaderboardTable.jsx
try { (() => {
function LeaderboardTable({
  rows,
  valueLabel = 'Pts',
  highlightSelf
}) {
  return /*#__PURE__*/React.createElement("div", {
    style: {
      display: 'flex',
      flexDirection: 'column',
      gap: 6,
      fontFamily: 'var(--font-body)'
    }
  }, rows.map((r, i) => {
    const tied = i > 0 && rows[i - 1].value === r.value;
    const rank = tied ? rows[i - 1]._rank : i + 1;
    r._rank = rank;
    const isSelf = highlightSelf && r.name === highlightSelf;
    const rankColor = rank === 1 ? 'var(--rank-1)' : rank === 2 ? 'var(--rank-2)' : rank === 3 ? 'var(--rank-3)' : 'var(--text-muted)';
    return /*#__PURE__*/React.createElement("div", {
      key: r.name + i,
      style: {
        display: 'grid',
        gridTemplateColumns: '32px 1fr auto',
        alignItems: 'center',
        gap: 12,
        background: isSelf ? 'var(--gold-wash)' : 'var(--surface-2)',
        border: isSelf ? '1px solid var(--gold-line)' : '1px solid var(--line)',
        borderRadius: 'var(--radius-sm)',
        padding: '10px 14px'
      }
    }, /*#__PURE__*/React.createElement("span", {
      className: "tnum",
      style: {
        fontFamily: 'var(--font-display)',
        fontSize: 15,
        color: rankColor
      }
    }, rank), /*#__PURE__*/React.createElement("span", {
      style: {
        fontSize: 15,
        fontWeight: 600,
        minWidth: 0,
        overflow: 'hidden',
        textOverflow: 'ellipsis',
        whiteSpace: 'nowrap'
      }
    }, r.name), /*#__PURE__*/React.createElement("span", {
      className: "tnum",
      style: {
        fontFamily: 'var(--font-display)',
        fontSize: 17,
        color: 'var(--text)'
      }
    }, r.value, " ", /*#__PURE__*/React.createElement("span", {
      style: {
        fontFamily: 'var(--font-body)',
        fontSize: 11,
        color: 'var(--text-muted)',
        fontWeight: 500
      }
    }, valueLabel)));
  }));
}
Object.assign(__ds_scope, { LeaderboardTable });
})(); } catch (e) { __ds_ns.__errors.push({ path: "components/leaderboard/LeaderboardTable.jsx", error: String((e && e.message) || e) }); }

// components/leaderboard/LeaderboardTabs.jsx
try { (() => {
function LeaderboardTabs({
  tabs,
  active,
  onChange
}) {
  return /*#__PURE__*/React.createElement("div", {
    style: {
      display: 'flex',
      gap: 6,
      overflowX: 'auto',
      paddingBottom: 2,
      fontFamily: 'var(--font-body)'
    }
  }, tabs.map(t => {
    const isActive = t === active;
    return /*#__PURE__*/React.createElement("button", {
      key: t,
      onClick: () => onChange && onChange(t),
      style: {
        flex: '0 0 auto',
        whiteSpace: 'nowrap',
        background: isActive ? 'var(--gold)' : 'var(--surface-2)',
        color: isActive ? '#181205' : 'var(--text-muted)',
        border: isActive ? 'none' : '1px solid var(--line)',
        borderRadius: 'var(--radius-pill)',
        padding: '8px 16px',
        fontSize: 13.5,
        fontWeight: 700,
        cursor: 'pointer'
      }
    }, t);
  }));
}
Object.assign(__ds_scope, { LeaderboardTabs });
})(); } catch (e) { __ds_ns.__errors.push({ path: "components/leaderboard/LeaderboardTabs.jsx", error: String((e && e.message) || e) }); }

// components/moment/Countdown.jsx
try { (() => {
const {
  useState,
  useEffect
} = React;
function remaining(target) {
  const diff = target - Date.now();
  if (diff <= 0) return null;
  const mins = Math.floor(diff / 60000);
  return {
    d: Math.floor(mins / 1440),
    h: Math.floor(mins / 60) % 24,
    m: mins % 60
  };
}
function Countdown({
  target,
  variant = 'hero',
  label = 'Il reste',
  startedLabel = "C'est maintenant"
}) {
  const targetMs = typeof target === 'string' ? new Date(target).getTime() : target;
  const [t, setT] = useState(() => remaining(targetMs));
  useEffect(() => {
    const id = setInterval(() => setT(remaining(targetMs)), 1000);
    return () => clearInterval(id);
  }, [targetMs]);
  if (!t) {
    return /*#__PURE__*/React.createElement("div", {
      style: {
        fontFamily: 'var(--font-display)',
        textTransform: 'uppercase',
        color: 'var(--gold)',
        fontSize: variant === 'hero' ? 'var(--display-sm)' : 20,
        textAlign: 'center'
      }
    }, startedLabel);
  }
  const cells = [{
    v: t.d,
    u: 'jours'
  }, {
    v: t.h,
    u: 'heures'
  }, {
    v: t.m,
    u: 'minutes'
  }];
  if (variant === 'compact') {
    return /*#__PURE__*/React.createElement("div", {
      className: "tnum",
      style: {
        display: 'inline-flex',
        alignItems: 'baseline',
        gap: 8,
        fontFamily: 'var(--font-body)'
      }
    }, /*#__PURE__*/React.createElement("span", {
      style: {
        fontSize: 11,
        color: 'var(--text-muted)',
        textTransform: 'uppercase',
        letterSpacing: '.08em'
      }
    }, label), cells.map(c => /*#__PURE__*/React.createElement("span", {
      key: c.u,
      style: {
        fontFamily: 'var(--font-display)',
        fontSize: 17,
        color: 'var(--gold)'
      }
    }, c.v, /*#__PURE__*/React.createElement("span", {
      style: {
        fontFamily: 'var(--font-body)',
        fontSize: 10.5,
        color: 'var(--text-muted)',
        marginLeft: 2
      }
    }, c.u[0]))));
  }
  return /*#__PURE__*/React.createElement("div", {
    style: {
      display: 'flex',
      flexDirection: 'column',
      alignItems: 'center',
      gap: 12,
      fontFamily: 'var(--font-body)'
    }
  }, /*#__PURE__*/React.createElement("div", {
    style: {
      fontSize: 12,
      fontWeight: 700,
      letterSpacing: '.17em',
      textTransform: 'uppercase',
      color: 'var(--text-muted)'
    }
  }, label), /*#__PURE__*/React.createElement("div", {
    className: "tnum",
    style: {
      display: 'flex',
      background: 'var(--surface)',
      border: '1px solid var(--line)',
      borderRadius: 'var(--radius-md)',
      overflow: 'hidden'
    }
  }, cells.map((c, i) => /*#__PURE__*/React.createElement("div", {
    key: c.u,
    style: {
      flex: 1,
      padding: '18px 22px',
      textAlign: 'center',
      borderLeft: i > 0 ? '1px solid var(--line)' : 'none'
    }
  }, /*#__PURE__*/React.createElement("div", {
    style: {
      fontFamily: 'var(--font-display)',
      fontSize: 42,
      lineHeight: 1,
      color: 'var(--gold)'
    }
  }, c.v), /*#__PURE__*/React.createElement("div", {
    style: {
      fontSize: 11,
      letterSpacing: '.08em',
      textTransform: 'uppercase',
      color: 'var(--text-muted)',
      marginTop: 8
    }
  }, c.u)))));
}
Object.assign(__ds_scope, { Countdown });
})(); } catch (e) { __ds_ns.__errors.push({ path: "components/moment/Countdown.jsx", error: String((e && e.message) || e) }); }

// components/moment/Podium.jsx
try { (() => {
const rankColor = r => r === 1 ? 'var(--rank-1)' : r === 2 ? 'var(--rank-2)' : r === 3 ? 'var(--rank-3)' : 'var(--text-muted)';
const heightFor = r => r === 1 ? 180 : r === 2 ? 140 : r === 3 ? 108 : 84;
function Podium({
  entries,
  valueLabel = 'pts'
}) {
  // ordre d'affichage classique: 2, 1, 3, puis le reste en dessous
  const top3 = entries.slice(0, 3);
  const rest = entries.slice(3);
  const order = top3.length === 3 ? [top3[1], top3[0], top3[2]] : top3;
  return /*#__PURE__*/React.createElement("div", {
    style: {
      display: 'flex',
      flexDirection: 'column',
      gap: 28,
      alignItems: 'center',
      fontFamily: 'var(--font-body)'
    }
  }, /*#__PURE__*/React.createElement("div", {
    style: {
      display: 'flex',
      alignItems: 'flex-end',
      gap: 14
    }
  }, order.map((e, i) => {
    const rank = entries.indexOf(e) + 1;
    return /*#__PURE__*/React.createElement("div", {
      key: e.name,
      style: {
        display: 'flex',
        flexDirection: 'column',
        alignItems: 'center',
        gap: 10,
        width: 116
      }
    }, /*#__PURE__*/React.createElement("div", {
      style: {
        fontSize: 15,
        fontWeight: 700,
        color: '#fff',
        textAlign: 'center',
        textWrap: 'balance'
      }
    }, e.name), /*#__PURE__*/React.createElement("div", {
      className: "tnum",
      style: {
        fontFamily: 'var(--font-display)',
        fontSize: 20,
        color: rankColor(rank)
      }
    }, e.value, " ", /*#__PURE__*/React.createElement("span", {
      style: {
        fontSize: 11,
        fontFamily: 'var(--font-body)',
        opacity: .7
      }
    }, valueLabel)), /*#__PURE__*/React.createElement("div", {
      style: {
        width: '100%',
        height: heightFor(rank),
        borderRadius: '10px 10px 0 0',
        background: 'linear-gradient(180deg, rgba(255,255,255,.08), rgba(255,255,255,.02))',
        border: `2px solid ${rankColor(rank)}`,
        borderBottom: 'none',
        display: 'flex',
        justifyContent: 'center',
        paddingTop: 12
      }
    }, /*#__PURE__*/React.createElement("span", {
      style: {
        width: 34,
        height: 34,
        borderRadius: '50%',
        background: rankColor(rank),
        color: '#181205',
        display: 'flex',
        alignItems: 'center',
        justifyContent: 'center',
        fontFamily: 'var(--font-display)',
        fontSize: 16
      }
    }, rank)));
  })), rest.length > 0 && /*#__PURE__*/React.createElement("div", {
    style: {
      display: 'flex',
      flexDirection: 'column',
      gap: 6,
      width: '100%',
      maxWidth: 420
    }
  }, rest.map((e, i) => /*#__PURE__*/React.createElement("div", {
    key: e.name,
    style: {
      display: 'flex',
      justifyContent: 'space-between',
      padding: '8px 16px',
      background: 'rgba(255,255,255,.06)',
      borderRadius: 'var(--radius-sm)',
      color: '#fff'
    }
  }, /*#__PURE__*/React.createElement("span", null, i + 4, ". ", e.name), /*#__PURE__*/React.createElement("span", {
    className: "tnum"
  }, e.value, " ", valueLabel)))));
}
Object.assign(__ds_scope, { Podium });
})(); } catch (e) { __ds_ns.__errors.push({ path: "components/moment/Podium.jsx", error: String((e && e.message) || e) }); }

// ui_kits/olympiade/AnnounceScreen.jsx
try { (() => {
function AnnounceScreen({
  mode = 'mobile'
}) {
  const {
    EventHeader,
    Countdown,
    Button,
    BalancePill
  } = window.OlympiadeDeLAdresseDesignSystem_c81a89;
  const isWeb = mode === 'web';
  const target = new Date('2026-10-10T10:00:00+02:00').getTime();
  return /*#__PURE__*/React.createElement("div", {
    "data-theme": "light",
    style: {
      background: 'var(--bg)',
      minHeight: '100%',
      fontFamily: 'var(--font-body)',
      color: 'var(--text)',
      display: 'flex',
      flexDirection: 'column',
      alignItems: 'center',
      justifyContent: 'center',
      gap: isWeb ? 40 : 28,
      padding: isWeb ? 64 : 28,
      textAlign: 'center'
    }
  }, /*#__PURE__*/React.createElement("button", {
    style: {
      background: 'none',
      border: 'none',
      padding: 0,
      cursor: 'default',
      color: 'var(--text-muted)',
      fontSize: 12,
      fontWeight: 700,
      letterSpacing: '.16em',
      textTransform: 'uppercase'
    }
  }, "BetClash"), /*#__PURE__*/React.createElement("div", null, /*#__PURE__*/React.createElement("div", {
    style: {
      fontFamily: 'var(--font-display)',
      textTransform: 'uppercase',
      color: 'var(--text)',
      fontSize: isWeb ? 'var(--display-lg)' : 'var(--display-sm)',
      lineHeight: 1.02
    }
  }, "Olympiade", /*#__PURE__*/React.createElement("br", null), "de l'adresse"), /*#__PURE__*/React.createElement("div", {
    style: {
      fontSize: isWeb ? 18 : 14.5,
      color: 'var(--text-muted)',
      marginTop: 14
    }
  }, "10 \u2013 11 octobre 2026 \xB7 duels, \xE9quipes et paris entre amis")), /*#__PURE__*/React.createElement(Countdown, {
    target: target,
    variant: "hero"
  }), /*#__PURE__*/React.createElement("div", {
    style: {
      display: 'flex',
      gap: 12,
      flexWrap: 'wrap',
      justifyContent: 'center'
    }
  }, /*#__PURE__*/React.createElement(Button, {
    variant: "primary",
    size: isWeb ? 'lg' : 'md'
  }, "Rejoindre l'\xE9v\xE8nement"), /*#__PURE__*/React.createElement(Button, {
    variant: "ghost",
    size: isWeb ? 'lg' : 'md'
  }, "Voir le r\xE8glement")));
}
window.AnnounceScreen = AnnounceScreen;
})(); } catch (e) { __ds_ns.__errors.push({ path: "ui_kits/olympiade/AnnounceScreen.jsx", error: String((e && e.message) || e) }); }

// ui_kits/olympiade/BetPanelScreen.jsx
try { (() => {
function BetPanelScreen({
  mode = 'mobile',
  data,
  duel
}) {
  const {
    BetSlip,
    DuelCard
  } = window.OlympiadeDeLAdresseDesignSystem_c81a89;
  const isWeb = mode === 'web';
  const [side, setSide] = React.useState('a');
  const [stake, setStake] = React.useState('20');
  const picked = duel[side];
  if (!isWeb) {
    return /*#__PURE__*/React.createElement("div", {
      style: {
        background: 'var(--bg)',
        minHeight: '100%',
        padding: 16,
        fontFamily: 'var(--font-body)',
        display: 'flex',
        flexDirection: 'column',
        gap: 16
      }
    }, /*#__PURE__*/React.createElement("div", {
      style: {
        fontFamily: 'var(--font-display)',
        fontSize: 18,
        color: '#fff',
        textTransform: 'uppercase'
      }
    }, "Ton pari"), /*#__PURE__*/React.createElement(DuelCard, {
      game: duel.game,
      round: duel.round,
      status: duel.status,
      a: {
        ...duel.a,
        selected: side === 'a'
      },
      b: {
        ...duel.b,
        selected: side === 'b'
      },
      onPick: setSide
    }), /*#__PURE__*/React.createElement(BetSlip, {
      pick: picked.label,
      odds: picked.odds,
      balance: data.balance,
      stake: stake,
      onStakeChange: setStake
    }));
  }
  return /*#__PURE__*/React.createElement("div", {
    style: {
      background: 'var(--bg)',
      minHeight: '100%',
      padding: 28,
      fontFamily: 'var(--font-body)',
      display: 'flex',
      gap: 28,
      justifyContent: 'center'
    }
  }, /*#__PURE__*/React.createElement("div", {
    style: {
      width: 340
    }
  }, /*#__PURE__*/React.createElement("div", {
    style: {
      fontFamily: 'var(--font-display)',
      fontSize: 22,
      color: '#fff',
      textTransform: 'uppercase',
      marginBottom: 14
    }
  }, "Ton pari"), /*#__PURE__*/React.createElement(DuelCard, {
    game: duel.game,
    round: duel.round,
    status: duel.status,
    a: {
      ...duel.a,
      selected: side === 'a'
    },
    b: {
      ...duel.b,
      selected: side === 'b'
    },
    onPick: setSide
  })), /*#__PURE__*/React.createElement(BetSlip, {
    pick: picked.label,
    odds: picked.odds,
    balance: data.balance,
    stake: stake,
    onStakeChange: setStake
  }));
}
window.BetPanelScreen = BetPanelScreen;
})(); } catch (e) { __ds_ns.__errors.push({ path: "ui_kits/olympiade/BetPanelScreen.jsx", error: String((e && e.message) || e) }); }

// ui_kits/olympiade/CreateEventScreen.jsx
try { (() => {
function CreateEventScreen({
  mode = 'mobile'
}) {
  const {
    Button
  } = window.OlympiadeDeLAdresseDesignSystem_c81a89;
  const isWeb = mode === 'web';
  const [name, setName] = React.useState('');
  const field = {
    display: 'flex',
    flexDirection: 'column',
    gap: 6
  };
  const label = {
    fontSize: 12,
    color: 'var(--text-muted)',
    fontWeight: 600
  };
  const input = {
    background: 'var(--surface-2)',
    border: '1px solid var(--line-strong)',
    borderRadius: 'var(--radius-sm)',
    padding: '12px 14px',
    color: 'var(--text)',
    fontSize: 15,
    fontFamily: 'var(--font-body)'
  };
  return /*#__PURE__*/React.createElement("div", {
    style: {
      background: 'var(--bg)',
      minHeight: '100%',
      padding: isWeb ? 40 : 20,
      fontFamily: 'var(--font-body)',
      display: 'flex',
      flexDirection: 'column',
      alignItems: 'center',
      gap: 24
    }
  }, /*#__PURE__*/React.createElement("div", {
    style: {
      display: 'flex',
      alignItems: 'center',
      gap: 8,
      alignSelf: isWeb ? 'flex-start' : 'center'
    }
  }, /*#__PURE__*/React.createElement("span", {
    style: {
      width: 20,
      height: 20,
      borderRadius: 5,
      border: '2px solid var(--text)',
      display: 'inline-block'
    }
  }), /*#__PURE__*/React.createElement("span", {
    style: {
      fontSize: 13,
      fontWeight: 800,
      letterSpacing: '.14em',
      textTransform: 'uppercase',
      color: 'var(--text)'
    }
  }, "BetClash")), /*#__PURE__*/React.createElement("div", {
    style: {
      width: '100%',
      maxWidth: 420,
      display: 'flex',
      flexDirection: 'column',
      gap: 18
    }
  }, /*#__PURE__*/React.createElement("div", null, /*#__PURE__*/React.createElement("div", {
    style: {
      fontSize: 20,
      fontWeight: 700,
      color: 'var(--text)'
    }
  }, "Nouvel \xE9v\xE8nement"), /*#__PURE__*/React.createElement("div", {
    style: {
      fontSize: 13,
      color: 'var(--text-muted)',
      marginTop: 4
    }
  }, "Un \xE9v\xE8nement, c'est un nom et des dates \u2014 il s'affiche dans le design de BetClash, sans couleur ni police \xE0 lui.")), /*#__PURE__*/React.createElement("label", {
    style: field
  }, /*#__PURE__*/React.createElement("span", {
    style: label
  }, "Nom de l'\xE9v\xE8nement"), /*#__PURE__*/React.createElement("input", {
    style: input,
    placeholder: "ex. Olympiade de l'adresse",
    value: name,
    onChange: e => setName(e.target.value)
  })), /*#__PURE__*/React.createElement("div", {
    style: {
      display: 'flex',
      gap: 12
    }
  }, /*#__PURE__*/React.createElement("label", {
    style: {
      ...field,
      flex: 1
    }
  }, /*#__PURE__*/React.createElement("span", {
    style: label
  }, "D\xE9but"), /*#__PURE__*/React.createElement("input", {
    type: "date",
    style: input
  })), /*#__PURE__*/React.createElement("label", {
    style: {
      ...field,
      flex: 1
    }
  }, /*#__PURE__*/React.createElement("span", {
    style: label
  }, "Fin"), /*#__PURE__*/React.createElement("input", {
    type: "date",
    style: input
  }))), /*#__PURE__*/React.createElement(Button, {
    variant: "secondary",
    fullWidth: true,
    disabled: true
  }, "Cr\xE9er l'\xE9v\xE8nement")));
}
window.CreateEventScreen = CreateEventScreen;
})(); } catch (e) { __ds_ns.__errors.push({ path: "ui_kits/olympiade/CreateEventScreen.jsx", error: String((e && e.message) || e) }); }

// ui_kits/olympiade/DuelsScreen.jsx
try { (() => {
function DuelsScreen({
  mode = 'mobile',
  data,
  eventName = "Olympiade de l'adresse"
}) {
  const {
    DuelCard,
    BetSlip,
    BalancePill,
    EmptyState,
    EventHeader
  } = window.OlympiadeDeLAdresseDesignSystem_c81a89;
  const isWeb = mode === 'web';
  const [pick, setPick] = React.useState(null);
  const [stake, setStake] = React.useState('15');
  const duels = data.duels;
  const feed = /*#__PURE__*/React.createElement("div", {
    style: {
      display: 'grid',
      gap: 12,
      gridTemplateColumns: isWeb ? 'repeat(auto-fill,minmax(300px,1fr))' : '1fr'
    }
  }, duels.length === 0 && /*#__PURE__*/React.createElement(EmptyState, {
    title: "Pas encore de duel",
    subtitle: "Le premier tour d\xE9marre bient\xF4t."
  }), duels.map((d, i) => /*#__PURE__*/React.createElement(DuelCard, {
    key: i,
    game: d.game,
    round: d.round,
    status: d.status,
    a: {
      ...d.a,
      selected: pick && pick.duel === i && pick.side === 'a'
    },
    b: {
      ...d.b,
      selected: pick && pick.duel === i && pick.side === 'b'
    },
    onPick: side => setPick({
      duel: i,
      side,
      odds: d[side].odds,
      label: d[side].label
    })
  })));
  const header = /*#__PURE__*/React.createElement("div", {
    style: {
      display: 'flex',
      alignItems: 'flex-start',
      justifyContent: 'space-between',
      gap: 12,
      marginBottom: 16
    }
  }, /*#__PURE__*/React.createElement(EventHeader, {
    eventName: eventName,
    eventTagline: "Duels \xE0 venir \u2014 cotes en direct",
    size: isWeb ? 'lg' : 'md',
    onSwitchEvent: () => {}
  }), /*#__PURE__*/React.createElement(BalancePill, {
    amount: data.balance,
    cap: Math.floor(data.balance * 0.2),
    size: isWeb ? 'lg' : 'md'
  }));
  if (!isWeb) {
    return /*#__PURE__*/React.createElement("div", {
      style: {
        minHeight: '100%',
        background: 'var(--bg)',
        padding: 16,
        fontFamily: 'var(--font-body)'
      }
    }, header, feed, pick && /*#__PURE__*/React.createElement("div", {
      style: {
        position: 'fixed',
        left: 0,
        right: 0,
        bottom: 0,
        padding: 16,
        background: 'linear-gradient(180deg, transparent, var(--bg) 30%)'
      }
    }, /*#__PURE__*/React.createElement(BetSlip, {
      pick: pick.label,
      odds: pick.odds,
      balance: data.balance,
      stake: stake,
      onStakeChange: setStake,
      onConfirm: () => setPick(null)
    })));
  }
  return /*#__PURE__*/React.createElement("div", {
    style: {
      minHeight: '100%',
      background: 'var(--bg)',
      display: 'grid',
      gridTemplateColumns: '220px 1fr 340px',
      gap: 24,
      padding: 28,
      fontFamily: 'var(--font-body)'
    }
  }, /*#__PURE__*/React.createElement("nav", {
    style: {
      display: 'flex',
      flexDirection: 'column',
      gap: 6
    }
  }, /*#__PURE__*/React.createElement("div", {
    style: {
      marginBottom: 16
    }
  }, /*#__PURE__*/React.createElement(EventHeader, {
    eventName: eventName,
    size: "md",
    onSwitchEvent: () => {}
  })), ['Duels', 'Équipes', 'Classements', 'Mon compte'].map((l, i) => /*#__PURE__*/React.createElement("div", {
    key: l,
    style: {
      padding: '10px 14px',
      borderRadius: 'var(--radius-sm)',
      background: i === 0 ? 'var(--surface-2)' : 'transparent',
      color: i === 0 ? '#fff' : 'var(--text-muted)',
      fontWeight: 600,
      fontSize: 14.5
    }
  }, l))), /*#__PURE__*/React.createElement("main", null, /*#__PURE__*/React.createElement("div", {
    style: {
      marginBottom: 16
    }
  }, /*#__PURE__*/React.createElement("div", {
    style: {
      fontSize: 13,
      color: 'var(--text-muted)'
    }
  }, "Duels \xE0 venir \u2014 cotes en direct")), feed), /*#__PURE__*/React.createElement("aside", null, /*#__PURE__*/React.createElement("div", {
    style: {
      display: 'flex',
      justifyContent: 'flex-end',
      marginBottom: 16
    }
  }, /*#__PURE__*/React.createElement(BalancePill, {
    amount: data.balance,
    cap: Math.floor(data.balance * 0.2),
    size: "lg"
  })), pick ? /*#__PURE__*/React.createElement(BetSlip, {
    pick: pick.label,
    odds: pick.odds,
    balance: data.balance,
    stake: stake,
    onStakeChange: setStake,
    onConfirm: () => setPick(null)
  }) : /*#__PURE__*/React.createElement(EmptyState, {
    title: "Aucun pari s\xE9lectionn\xE9",
    subtitle: "Clique une cote pour ouvrir le panneau de mise."
  })));
}
window.DuelsScreen = DuelsScreen;
})(); } catch (e) { __ds_ns.__errors.push({ path: "ui_kits/olympiade/DuelsScreen.jsx", error: String((e && e.message) || e) }); }

// ui_kits/olympiade/LeaderboardsScreen.jsx
try { (() => {
function LeaderboardsScreen({
  mode = 'mobile',
  data,
  tab,
  onTabChange,
  selfName
}) {
  const {
    LeaderboardTable,
    LeaderboardTabs,
    BalancePill,
    EventHeader
  } = window.OlympiadeDeLAdresseDesignSystem_c81a89;
  const isWeb = mode === 'web';
  const tabs = Object.keys(data.leaderboards);
  const active = tab || tabs[0];
  const rows = data.leaderboards[active];
  const unit = active === 'Parieurs' ? 'jetons' : 'pts';
  const content = /*#__PURE__*/React.createElement(React.Fragment, null, /*#__PURE__*/React.createElement(LeaderboardTabs, {
    tabs: tabs,
    active: active,
    onChange: onTabChange
  }), /*#__PURE__*/React.createElement("div", {
    style: {
      marginTop: 14
    }
  }, /*#__PURE__*/React.createElement(LeaderboardTable, {
    rows: rows,
    valueLabel: unit,
    highlightSelf: selfName
  })));
  if (!isWeb) {
    return /*#__PURE__*/React.createElement("div", {
      style: {
        background: 'var(--bg)',
        padding: 16,
        fontFamily: 'var(--font-body)',
        minHeight: '100%'
      }
    }, /*#__PURE__*/React.createElement("div", {
      style: {
        display: 'flex',
        justifyContent: 'space-between',
        alignItems: 'flex-start',
        marginBottom: 16
      }
    }, /*#__PURE__*/React.createElement(EventHeader, {
      eventName: "Classements",
      size: "md"
    }), /*#__PURE__*/React.createElement(BalancePill, {
      amount: data.balance
    })), content);
  }
  return /*#__PURE__*/React.createElement("div", {
    style: {
      background: 'var(--bg)',
      padding: 28,
      fontFamily: 'var(--font-body)',
      minHeight: '100%'
    }
  }, /*#__PURE__*/React.createElement("div", {
    style: {
      display: 'flex',
      justifyContent: 'space-between',
      alignItems: 'flex-start',
      marginBottom: 20
    }
  }, /*#__PURE__*/React.createElement(EventHeader, {
    eventName: "Classements",
    size: "lg"
  }), /*#__PURE__*/React.createElement(BalancePill, {
    amount: data.balance,
    size: "lg"
  })), /*#__PURE__*/React.createElement("div", {
    style: {
      maxWidth: 640
    }
  }, content));
}
window.LeaderboardsScreen = LeaderboardsScreen;
})(); } catch (e) { __ds_ns.__errors.push({ path: "ui_kits/olympiade/LeaderboardsScreen.jsx", error: String((e && e.message) || e) }); }

// ui_kits/olympiade/RevealScreen.jsx
try { (() => {
function RevealScreen({
  mode = 'mobile',
  entries
}) {
  const {
    Podium
  } = window.OlympiadeDeLAdresseDesignSystem_c81a89;
  const isWeb = mode === 'web';
  return /*#__PURE__*/React.createElement("div", {
    style: {
      minHeight: '100%',
      background: 'radial-gradient(circle at 50% -10%, var(--moment-bg), var(--moment-bg-2))',
      display: 'flex',
      flexDirection: 'column',
      alignItems: 'center',
      justifyContent: 'center',
      gap: 8,
      padding: isWeb ? 48 : 24,
      fontFamily: 'var(--font-body)',
      textAlign: 'center'
    }
  }, /*#__PURE__*/React.createElement("div", {
    style: {
      fontFamily: 'var(--font-display)',
      color: 'var(--moment-gold)',
      textTransform: 'uppercase',
      fontSize: isWeb ? 'var(--display-lg)' : 'var(--display-sm)',
      lineHeight: 1.02,
      marginBottom: 8
    }
  }, "Classement du", /*#__PURE__*/React.createElement("br", null), "samedi soir"), /*#__PURE__*/React.createElement(Podium, {
    entries: entries,
    valueLabel: "pts"
  }), /*#__PURE__*/React.createElement("div", {
    style: {
      marginTop: 24,
      color: 'rgba(255,255,255,.65)',
      fontSize: isWeb ? 15 : 13
    }
  }, "Les capitaines draftent leurs \xE9quipes maintenant."));
}
window.RevealScreen = RevealScreen;
})(); } catch (e) { __ds_ns.__errors.push({ path: "ui_kits/olympiade/RevealScreen.jsx", error: String((e && e.message) || e) }); }

// ui_kits/olympiade/ScoreEntryScreen.jsx
try { (() => {
function ScoreEntryScreen({
  mode = 'mobile',
  duel
}) {
  const {
    ScoreEntry,
    Button,
    Badge
  } = window.OlympiadeDeLAdresseDesignSystem_c81a89;
  const isWeb = mode === 'web';
  const [sets, setSets] = React.useState([{
    a: 0,
    b: 0
  }]);
  const onSetChange = (i, side, v) => setSets(sets.map((s, idx) => idx === i ? {
    ...s,
    [side]: Number(v)
  } : s));
  const addSet = () => setSets(sets.concat([{
    a: 0,
    b: 0
  }]));
  return /*#__PURE__*/React.createElement("div", {
    style: {
      background: 'var(--bg)',
      minHeight: '100%',
      padding: isWeb ? 28 : 16,
      fontFamily: 'var(--font-body)',
      display: 'flex',
      flexDirection: 'column',
      alignItems: isWeb ? 'center' : 'stretch',
      gap: 16
    }
  }, /*#__PURE__*/React.createElement("div", {
    style: {
      display: 'flex',
      alignItems: 'center',
      justifyContent: 'space-between',
      width: isWeb ? 420 : '100%'
    }
  }, /*#__PURE__*/React.createElement("div", {
    style: {
      fontFamily: 'var(--font-display)',
      fontSize: 18,
      color: '#fff',
      textTransform: 'uppercase'
    }
  }, "Saisie du score"), /*#__PURE__*/React.createElement(Badge, {
    kind: "live"
  }, "En direct")), /*#__PURE__*/React.createElement("div", {
    style: {
      fontSize: 13,
      color: 'var(--text-muted)',
      width: isWeb ? 420 : '100%'
    }
  }, duel.game, " \u2014 ", duel.round), /*#__PURE__*/React.createElement(ScoreEntry, {
    playerA: duel.a.label,
    playerB: duel.b.label,
    sets: sets,
    onSetChange: onSetChange,
    winTarget: 2
  }), /*#__PURE__*/React.createElement("div", {
    style: {
      display: 'flex',
      gap: 10,
      width: isWeb ? 420 : '100%'
    }
  }, /*#__PURE__*/React.createElement(Button, {
    variant: "secondary",
    onClick: addSet
  }, "+ Manche"), /*#__PURE__*/React.createElement(Button, {
    variant: "primary",
    fullWidth: true
  }, "Valider le duel")));
}
window.ScoreEntryScreen = ScoreEntryScreen;
})(); } catch (e) { __ds_ns.__errors.push({ path: "ui_kits/olympiade/ScoreEntryScreen.jsx", error: String((e && e.message) || e) }); }

// ui_kits/olympiade/data.js
try { (() => {
(function () {
  var SMALL_NAMES = ['Zoé', 'Karim', 'Momo', 'Fatou Diallo', 'Salomé-Alexandrine Vasseur-Dupont', 'Younes'];
  var LARGE_NAMES = SMALL_NAMES.concat(['Théo', 'Léa-Manon', 'Nils', 'Inès', 'Kevin', 'Yasmine Boukhris', 'Paul', 'Marguerite de Saint-Exupéry', 'Ali', 'Chloé', 'Enzo', 'Prisca Ndiaye-Lefebvre', 'Sami', 'Jade', 'Malo', 'Océane Quintard', 'Hugo', 'Mei-Ling']);
  var GAMES = ["Lancer de chaussette", "Le concours de billes le plus long du monde entier", "Pétanque express", "Mikado géant", "Tir à l'élastique", "Course à l'œuf et à la cuillère version extrême", "Fléchettes molles", "Bataille de ballons d'eau chronométrée", "Jenga debout", "Anneaux", "Le jeu du gobelet retourné inventé par tonton Marc", "Palet breton"];
  function seeded(i) {
    var x = Math.sin(i * 999.7) * 10000;
    return x - Math.floor(x);
  }
  function fmtOdds(v) {
    return v.toFixed(2).replace('.', ',');
  }
  function makeDuels(players, tours) {
    var duels = [];
    var k = 0;
    for (var r = 1; r <= tours; r++) {
      for (var i = 0; i < players.length; i += 2) {
        if (i + 1 >= players.length) break;
        k++;
        var s = seeded(k);
        var oddsA = 1.1 + seeded(k * 3) * 4.5;
        var oddsB = 1.1 + seeded(k * 7) * 4.5;
        var bettorsA = Math.round(2 + seeded(k * 11) * 22);
        var bettorsB = Math.round(2 + seeded(k * 13) * 22);
        var status = r === 1 && i === 0 ? 'live' : k <= players.length / 2 ? 'closed' : 'upcoming';
        duels.push({
          game: GAMES[k % GAMES.length],
          round: 'Tour ' + r,
          status: status,
          a: {
            label: players[i],
            odds: fmtOdds(oddsA),
            trend: seeded(k * 2) > .5 ? 'up' : 'down',
            bettors: bettorsA,
            selected: false
          },
          b: {
            label: players[i + 1],
            odds: fmtOdds(oddsB),
            trend: seeded(k * 5) > .5 ? 'up' : 'down',
            bettors: bettorsB,
            selected: false
          }
        });
      }
    }
    return duels;
  }
  function makeTeams(players, n) {
    var teams = [];
    for (var t = 0; t < n; t++) teams.push({
      name: 'Équipe ' + (t + 1),
      members: []
    });
    players.forEach(function (p, i) {
      teams[i % n].members.push(p);
    });
    return teams;
  }
  function makeLeaderboard(names, seedBase, max) {
    var rows = names.map(function (n, i) {
      return {
        name: n,
        value: Math.round(seeded(seedBase + i * 17) * max)
      };
    });
    rows.sort(function (a, b) {
      return b.value - a.value;
    });
    return rows;
  }
  function build(config) {
    var names = config === 'large' ? LARGE_NAMES : SMALL_NAMES;
    var tours = config === 'large' ? 6 : 3;
    var nTeams = config === 'large' ? 4 : 2;
    var duels = makeDuels(names, tours);
    return {
      players: names,
      teams: makeTeams(names, nTeams),
      duels: duels,
      leaderboards: {
        'Duels': makeLeaderboard(names, 1, 24),
        'Équipes': makeTeams(names, nTeams).map(function (t, i) {
          return {
            name: t.name,
            value: Math.round(seeded(2 + i * 5) * 40)
          };
        }).sort(function (a, b) {
          return b.value - a.value;
        }),
        'Parieurs': makeLeaderboard(names, 3, 260),
        'Créateurs': makeLeaderboard(names, 4, 60)
      },
      balance: 184
    };
  }
  window.OlympiadeData = {
    build: build,
    fmtOdds: fmtOdds
  };
})();
})(); } catch (e) { __ds_ns.__errors.push({ path: "ui_kits/olympiade/data.js", error: String((e && e.message) || e) }); }

__ds_ns.BetSlip = __ds_scope.BetSlip;

__ds_ns.DuelCard = __ds_scope.DuelCard;

__ds_ns.OddsButton = __ds_scope.OddsButton;

__ds_ns.Badge = __ds_scope.Badge;

__ds_ns.BalancePill = __ds_scope.BalancePill;

__ds_ns.Button = __ds_scope.Button;

__ds_ns.EventHeader = __ds_scope.EventHeader;

__ds_ns.EmptyState = __ds_scope.EmptyState;

__ds_ns.ScoreEntry = __ds_scope.ScoreEntry;

__ds_ns.LeaderboardTable = __ds_scope.LeaderboardTable;

__ds_ns.LeaderboardTabs = __ds_scope.LeaderboardTabs;

__ds_ns.Countdown = __ds_scope.Countdown;

__ds_ns.Podium = __ds_scope.Podium;

})();
