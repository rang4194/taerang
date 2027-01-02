/**
 * 'ai사일런트통계' 탭: AI가 무엇을 먼저 고르는지 막별로 보여줍니다.
 * 비율은 (고른 횟수 / 나온 횟수)입니다. 백업에 있는 모든 판으로, 판이 끝날 때마다 통째로 다시 만들므로 이 탭에 직접 적은 내용은 지워집니다.
 */
const STAT_KINDS = [
  ['지도', '지도'], ['상점', '상점에서 산 것'], ['카드 제거', '지운 카드'], ['카드 보상', '카드 보상'], ['카드 강화', '카드 강화'], ['이벤트', '미지'], ['휴식', '휴식'],
];
// 막마다 한 열. 1막은 합계와, 종류별로 나눈 값을 함께 보여줍니다. 종류를 모르는 판은 합계에만 들어갑니다.
const STAT_ACTS = [
  { title: '1막', act: 1 }, { title: '1막 지하 선착장', act: 1, type: 'UNDERDOCKS' }, { title: '1막 과성장', act: 1, type: 'OVERGROWTH' },
  { title: '2막', act: 2 }, { title: '3막', act: 3 },
];
const STAT_COLUMNS = ['고른 것', ...STAT_ACTS.map(part => part.title), '전체 비율', '고른 횟수', '나온 횟수', '승률변화 평균', '고른 판 승률'];
const STAT_WIDTHS = [150, 100, 115, 100, 100, 100, 75, 75, 75, 85, 85];
const STAT_FORMATS = ['@', ...STAT_ACTS.map(() => '@'), '0%', '0', '0', '0.00%', '0%'];
// 맨 왼쪽 표: 막마다 평균 몇 번 갔는지. 그 막을 끝낸 판만 셉니다.
const VISIT_COLUMNS = ['가는 곳', ...STAT_ACTS.map(part => part.title), '세 막 합계'];
const VISIT_PLACES = ['적', '엘리트', '미지', '휴식', '상인', '보물'];
// 그 옆 표: 막마다 카드 보상에서 본 카드를 집은 비율로 매긴 티어. 강화된 카드(+)도 같은 카드로 셉니다.
const TIERS = [['S', 0.8, '#f4b6b6'], ['A', 0.6, '#f9d5a7'], ['B', 0.4, '#fff2b3'], ['C', 0.2, '#cfe8c9'], ['D', 0, '#d5dbe3']];
const TIER_ACTS = [1, 2, 3];
const TIER_COLUMNS = ['티어', '카드', '소속', '집은 비율', '집은/나온'];
const TIER_WIDTHS = [50, 140, 65, 80, 80];
const TIER_FORMATS = ['@', '@', '@', '0%', '@'];
const TIER_SKIP = '넘기기';
const TIER_START = VISIT_COLUMNS.length + 2;
const STAT_START = TIER_START + TIER_ACTS.length * (TIER_COLUMNS.length + 1);
// 그 아래 표: 상점에 들른 것 중 산 비율과 지운 비율
const SHOP_COLUMNS = ['상점에서', ...STAT_ACTS.map(part => part.title), '전체'];
const SHOP_ROW = 4 + VISIT_PLACES.length + 2;
const SHOP_REMOVAL = '카드 제거';
const TIER_ROW = SHOP_ROW + 4;
// 맨 아래 표: 막을 시작할 때 만나는 고대의 존재에게서 고른 것. 누구를 만나는지는 판마다 달라서 상대별로 나눕니다.
const ANCIENT_ACTS = [['니오우'], ['오로바스', '파엘', '테즈카타라', '다브'], ['노누파이페', '탄스', '바쿠', '다브']];
// 한 상대가 차지하는 줄: 이름 한 줄, 선택지 많아야 12줄, 빈 줄 하나. 1막은 니오우뿐이라 아래로 길게 씁니다.
const ANCIENT_HEIGHT = 14;
const ANCIENT_COLUMNS = TIER_ACTS.flatMap(act => [`${act}막 시작`, '고른 비율']);
const ANCIENT_ROW = TIER_ROW + TIERS.length + 2;
// 열 구성을 바꾸면 이 값도 바꿉니다. 예전 구성으로 만든 탭을 새로 그립니다.
const STAT_LAYOUT = '통계 구성 8';
// 끝난 판이 없어도 이만큼 지났으면 다시 셉니다.
const STAT_MINUTES = 10;

function refreshAiStats(name) {
  const source = findAiTab(name);
  if (!source) return;
  const { choices, results } = readAiSummaries(name);
  const visits = [...aiVisits(choices), Array(SHOP_COLUMNS.length).fill(''), SHOP_COLUMNS, ...aiShops(choices), [''], ...tierGuide(), [''], ['고대의 존재'], ANCIENT_COLUMNS, ...aiAncients(choices)];
  const tiers = aiTiers(choices);
  const stats = aiStats(choices);
  const width = STAT_START - 1 + STAT_KINDS.length * (STAT_COLUMNS.length + 1) - 1;
  const height = Math.max(visits.length, ...[...tiers, ...stats].map(rows => rows.length));
  const sheet = aiStatsTab(name, width);
  const last = sheet.getLastRow();
  const missing = height + 3 - sheet.getMaxRows();
  if (missing > 0) sheet.insertRowsAfter(sheet.getMaxRows(), missing + 200);
  // 줄이 줄었을 때 예전 값이 남지 않도록 있던 줄까지 덮어씁니다.
  const grid = Array.from({ length: Math.max(height, last - 3) }, () => Array(width).fill(''));
  visits.forEach((row, r) => row.forEach((value, c) => { grid[r][c] = value; }));
  tiers.forEach((rows, b) => rows.forEach((row, r) => row.forEach((value, c) => { grid[r][TIER_START - 1 + b * (TIER_COLUMNS.length + 1) + c] = value; })));
  stats.forEach((rows, b) => rows.forEach((row, r) => row.forEach((value, c) => { grid[r][STAT_START - 1 + b * (STAT_COLUMNS.length + 1) + c] = value; })));
  sheet.getRange(4, 1, grid.length, width).setValues(grid);
  const tally = result => results.filter(value => value === result).length;
  const won = tally('승리');
  const over = won + tally('패배');
  const title = `${results.length}판 · 승리 ${won} · 패배 ${over - won} · 중단 ${tally('중단')} · 진행 중 ${results.length - over - tally('중단')}${over ? ` · 승률 ${(won / over * 100).toFixed(1)}%` : ''}`;
  const mean = values => values.length ? values.reduce((a, b) => a + b, 0) / values.length : '';
  const summary = AI_BLOCKS.map((_, block) => {
    const here = choices.filter(choice => choice.block === block);
    const numbers = column => here.map(choice => choice.cells[column]).filter(value => value !== '');
    const gaps = numbers('최선과 차이');
    return [here.length, gaps.length ? gaps.filter(gap => gap === 0).length / gaps.length : '', mean(gaps), mean(numbers('승률변화'))];
  });
  source.getRange(3, 2, AI_SUMMARY.length, AI_BLOCKS.length).setValues(AI_SUMMARY.map((_, i) => summary.map(values => values[i])));
  source.getRange(1, 1).setValue(title + (results.length > AI_SHOWN ? ` (아래에는 최근 ${AI_SHOWN}판쯤만 보입니다)` : ''));
  sheet.getRange(1, 1).setValue(`AI가 고른 비율 (고른 횟수/나온 횟수) · ${title}`);
  sheet.getRange(1, 2).setNote(String(Date.now()));
}

/** 통계를 센 지 오래됐는지. 센 시각은 통계 탭 B1 메모에 있습니다. */
function areAiStatsOld(name) {
  const sheet = SpreadsheetApp.getActive().getSheetByName(name + '통계');
  return !sheet || Date.now() - Number(sheet.getRange(1, 2).getNote()) > STAT_MINUTES * 60000;
}

/** 한 판에서 통계에 쓰는 값만 짧게 모은 글. 백업 2열에 들어갑니다. */
function aiSummary(lines) {
  const run = JSON.parse(lines[0]);
  const short = value => value === '' ? '' : Number(value.toFixed(5));
  const choices = aiChoices(lines).map(({ block, cells }) => [cells['종류'], cells['위치'], cells['고른 것'], cells['선택지'].replace(/ -?\d+\.\d%(?= \/ |$)/g, ''), short(cells['승률변화']), short(cells['최선과 차이']), block]);
  const text = JSON.stringify({ result: run.result || '진행 중', act1: run.act1, choices });
  return text.length < 49000 ? text : ''; // 한 칸에는 5만 자까지만 들어갑니다.
}

/** 백업의 요약을 선택 하나당 한 묶음으로 읽습니다. */
function readAiSummaries(name) {
  const sheet = aiBackupTab(name);
  const last = sheet ? sheet.getLastRow() : 0;
  const choices = [];
  const results = [];
  for (let row = 1; row <= last; row += 200) {
    sheet.getRange(row, 1, Math.min(200, last - row + 1), 2).getValues().forEach(([id, text]) => {
      if (id === '') return;
      if (text === '') return console.warn('통계에서 뺀 판: ' + id);
      const run = JSON.parse(text);
      results.push(run.result);
      for (const [kind, place, picked, offered, gain, gap, block] of run.choices) choices.push({ kind, block, type: run.act1, cells: { '판 번호': id, '결과': run.result, '위치': place, '고른 것': picked, '선택지': offered, '승률변화': gain, '최선과 차이': gap } });
    });
  }
  return { choices, results };
}

/** 그 막의 열에 들어갈 값인지 */
function inAct(part, act, type) {
  return part.act === act && (!part.type || part.type === type);
}

/** 막마다 어떤 칸에 평균 몇 번 갔는지 셉니다. */
function aiVisits(choices) {
  const runs = new Map();
  for (const { kind, cells, type } of choices) {
    const spot = String(cells['위치']).match(/^(\d+)-(\d+) ?(.*)$/);
    if (!spot) continue;
    const [act, room, place] = [Number(spot[1]), Number(spot[2]), spot[3]];
    const id = cells['판 번호'];
    if (!runs.has(id)) runs.set(id, { won: false, type, acts: {} });
    const run = runs.get(id);
    run.won = run.won || cells['결과'] === '승리';
    const rooms = run.acts[act] = run.acts[act] || {};
    if (place) rooms[room] = place;
    // 다음 칸에서 고를 것이 없었으면 기록이 없으므로, 지도에서 고른 것으로 채웁니다.
    if (kind === '지도' && !rooms[room + 1]) rooms[room + 1] = String(cells['고른 것']);
  }
  const counts = STAT_ACTS.map(part => {
    const act = part.act;
    const done = [...runs.values()].filter(run => inAct(part, act, run.type) && run.acts[act] && (run.won || run.acts[act + 1])).map(run => visitedRooms(run.acts[act], act));
    return { done: done.length, of: place => done.reduce((sum, rooms) => sum + rooms.filter(name => name === place).length, 0) };
  });
  const rows = VISIT_PLACES.map(place => {
    const means = counts.map(count => count.done ? count.of(place) / count.done : '');
    const whole = means.filter((mean, i) => !STAT_ACTS[i].type);
    return [place, ...means, whole.includes('') ? '' : whole.reduce((a, b) => a + b, 0)];
  });
  return [...rows, ['막을 끝낸 판', ...counts.map(count => count.done), '']];
}

/** 첫 칸(고대의 존재)과 보스를 뺀 칸들. 갈 길이 하나뿐이라 기록이 없는 칸은 지도 규칙으로 채웁니다. */
function visitedRooms(rooms, act) {
  const at = name => Number(Object.keys(rooms).find(room => rooms[room] === name)) || 0;
  // 보스 바로 앞은 늘 휴식, 보스 7칸 앞은 늘 보물입니다.
  const boss = at('보스') || (at('보물') ? at('보물') + 7 : 18 - act);
  const found = [];
  for (let room = 2; room < boss; room++) found.push(room === boss - 1 ? '휴식' : room === boss - 7 ? '보물' : rooms[room] || '미지');
  return found;
}

/** 비율의 한 번으로 셀 묶음. 상점은 살 때마다 남은 물건을 다시 고르므로, 한 번 들른 것을 한 번으로 묶습니다. */
function statUnits(choices, kind) {
  const units = new Map();
  choices.forEach(({ cells, type }, i) => {
    const key = kind === '상점' ? `${cells['판 번호']} ${cells['위치']}` : i;
    if (!units.has(key)) units.set(key, { act: Number(String(cells['위치']).split('-')[0]), type, offered: new Set(), picked: new Set(), gains: new Map(), cells });
    const unit = units.get(key);
    const offered = String(cells['선택지']).split(' / ').map(text => text.replace(/ -?\d+\.\d%$/, ''));
    const text = String(cells['고른 것']);
    const picked = offered.includes(text) ? [text] : text.split(', ');
    // 상점에서는 나가기와 포션 버리기·사용을 빼고 살 수 있는 것만 셉니다.
    const named = options => kind !== '상점' ? options
      : options.filter(option => option && !['떠나기', '나가기'].includes(option) && !/ (버리기|사용)$/.test(option)).map(option => option === '카드 제거 서비스' ? SHOP_REMOVAL : option);
    named(offered).forEach(option => unit.offered.add(option));
    named(picked).forEach(option => unit.picked.add(option));
    if (cells['승률변화'] !== '') named(picked).forEach(option => unit.gains.set(option, Number(cells['승률변화'])));
  });
  return [...units.values()];
}

/** 상점에 들른 것 중 무엇이라도 산 비율과 카드를 지운 비율 */
function aiShops(choices) {
  const visits = statUnits(choices.filter(choice => choice.kind === '상점'), '상점');
  const row = (title, bought) => {
    const rate = found => found.length ? `${Math.round(found.filter(bought).length / found.length * 100)}% (${found.filter(bought).length}/${found.length})` : '';
    return [title, ...STAT_ACTS.map(part => rate(visits.filter(visit => inAct(part, visit.act, visit.type)))), rate(visits)];
  };
  return [
    row('물건을 산 비율', visit => [...visit.picked].some(option => option !== SHOP_REMOVAL)),
    row('카드를 지운 비율', visit => visit.picked.has(SHOP_REMOVAL)),
  ];
}

/** 막마다 카드 보상에서 본 카드의 [티어, 카드, 소속, 집은 비율, 집은/나온]. 많이 집는 순서입니다. */
function aiTiers(choices) {
  const units = statUnits(choices.filter(choice => choice.kind === '카드 보상'), '카드 보상');
  const owners = new Map(Object.entries(CARD_OWNERS).flatMap(([owner, names]) => names.split('/').map(name => [name, owner])));
  return TIER_ACTS.map(act => {
    const cards = new Map();
    const names = options => new Set([...options].filter(option => option && option !== TIER_SKIP).map(option => option.replace(/\+\d*$/, '')));
    for (const unit of units) {
      if (unit.act !== act) continue;
      const picked = names(unit.picked);
      for (const name of names(unit.offered)) {
        const card = cards.get(name) || { name, shown: 0, taken: 0 };
        card.shown++;
        if (picked.has(name)) card.taken++;
        cards.set(name, card);
      }
    }
    const rate = card => card.taken / card.shown;
    return [...cards.values()].sort((a, b) => rate(b) - rate(a) || b.shown - a.shown)
      .map(card => [TIERS.find(([, from]) => rate(card) >= from)[0], card.name, owners.get(card.name) || '', rate(card), `${card.taken}/${card.shown}`]);
  });
}

/** 티어를 나누는 기준을 적은 작은 표 */
function tierGuide() {
  return [['티어 기준', '집은 비율'], ...TIERS.map(([tier, from]) => [tier, from ? `${from * 100}% 이상` : '그 아래'])];
}

/** 막마다 두 칸씩, 만난 상대별로 [선택지, 고른 비율]을 많이 고르는 순서로 놓습니다. */
function aiAncients(choices) {
  // 고대의 존재는 늘 막의 첫 칸입니다. 그 자리에서 쓸 수 있던 포션도 선택지로 오지만 목록에 없어 빠집니다.
  const units = statUnits(choices.filter(({ kind, cells }) => kind === '이벤트' && /^\d+-1( 고대의 존재)?$/.test(cells['위치'])), '이벤트');
  // 바다 유리는 카드를 주는 캐릭터마다 이름이 다릅니다.
  const plain = option => /^(톱니|복잡한|악마|리치|귀족|맹독) 유리$/.test(option) ? '바다 유리' : option;
  const grid = Array.from({ length: Math.max(...ANCIENT_ACTS.map(names => names.length)) * ANCIENT_HEIGHT }, () => Array(ANCIENT_COLUMNS.length).fill(''));
  ANCIENT_ACTS.forEach((names, b) => names.forEach((ancient, k) => {
    const gifts = new Map(ANCIENT_GIFTS[ancient].split('/').map(name => [name, { name, shown: 0, taken: 0 }]));
    let met = 0;
    for (const unit of units) {
      if (unit.act !== b + 1) continue;
      const offered = [...unit.offered].filter(option => gifts.has(plain(option)));
      if (offered.length) met++;
      for (const option of offered) {
        const gift = gifts.get(plain(option));
        gift.shown++;
        if (unit.picked.has(option)) gift.taken++;
      }
    }
    const rate = gift => gift.taken / gift.shown;
    const rows = [...gifts.values()].filter(gift => gift.shown).sort((x, y) => rate(y) - rate(x) || y.shown - x.shown)
      .map(gift => [gift.name, `${Math.round(rate(gift) * 100)}% (${gift.taken}/${gift.shown})`]);
    [[ancient, `${met}번 만남`], ...rows].forEach((row, r) => row.forEach((value, c) => { grid[k * ANCIENT_HEIGHT + r][b * 2 + c] = value; }));
  }));
  return grid;
}

function aiStats(choices) {
  return STAT_KINDS.map(([kind]) => {
    const all = new Map();
    for (const { act, type, offered, picked, gains, cells } of statUnits(choices.filter(choice => choice.kind === kind), kind)) {
      // 할 수 있는 것이 하나뿐이던 휴식은 고른 것이 아니므로 비율에서 뺍니다.
      if (kind === '휴식' && offered.size < 2) continue;
      for (const option of offered) {
        if (!all.has(option)) all.set(option, { option, shown: STAT_ACTS.map(() => 0), taken: STAT_ACTS.map(() => 0), gains: [], runs: new Map() });
        const item = all.get(option);
        const add = counts => STAT_ACTS.forEach((part, i) => { if (inAct(part, act, type)) counts[i]++; });
        add(item.shown);
        if (!picked.has(option)) continue;
        add(item.taken);
        if (gains.has(option)) item.gains.push(gains.get(option));
        if (['승리', '패배'].includes(cells['결과'])) item.runs.set(cells['판 번호'], cells['결과'] === '승리');
      }
    }
    // 1막을 종류별로 나눈 열은 합계에 이미 있으므로 더하지 않습니다.
    const sum = counts => counts.reduce((total, count, i) => STAT_ACTS[i].type ? total : total + count, 0);
    const rate = (taken, shown) => shown ? `${Math.round(taken / shown * 100)}% (${taken}/${shown})` : '';
    // 한두 번 나온 것이 맨 위로 오지 않도록, 적게 나온 것은 순서를 낮춰 잡습니다.
    const rank = item => (sum(item.taken) + 1) / (sum(item.shown) + 3);
    return [...all.values()].sort((a, b) => rank(b) - rank(a) || sum(b.shown) - sum(a.shown)).map(item => {
      const [taken, shown] = [sum(item.taken), sum(item.shown)];
      const wins = [...item.runs.values()];
      return [item.option, ...STAT_ACTS.map((part, i) => rate(item.taken[i], item.shown[i])), shown ? taken / shown : '', taken, shown,
        item.gains.length ? item.gains.reduce((a, b) => a + b, 0) / item.gains.length : '', wins.length ? wins.filter(Boolean).length / wins.length : ''];
    });
  });
}

function aiStatsTab(name, width) {
  const book = SpreadsheetApp.getActive();
  const note = 'AI 통계 ' + name;
  const isMine = sheet => sheet && sheet.getRange(1, 1).getNote() === note;
  const base = name + '통계';
  let sheet = book.getSheetByName(base);
  if (!isMine(sheet)) sheet = book.getSheets().find(isMine) || sheet;
  const old = isMine(sheet);
  if (old && sheet.getRange(2, 1).getNote() === STAT_LAYOUT) return sheet;
  if (old) sheet.clear();
  let title = base;
  for (let n = 2; sheet && sheet.getLastRow() > 0; n++) {
    title = `${base} (${n})`;
    sheet = book.getSheetByName(title);
  }
  if (!sheet) sheet = addTab(title, 1);

  if (width > sheet.getMaxColumns()) sheet.insertColumnsAfter(sheet.getMaxColumns(), width - sheet.getMaxColumns());
  sheet.getRange(1, 1, sheet.getMaxRows(), width).setHorizontalAlignment('center').setVerticalAlignment('middle').setWrapStrategy(SpreadsheetApp.WrapStrategy.CLIP);
  sheet.getRange(1, 1, 3, width).setFontWeight('bold');
  sheet.getRange(1, 1).setHorizontalAlignment('left').setWrapStrategy(SpreadsheetApp.WrapStrategy.OVERFLOW);
  sheet.getRange(2, 1).setValue('막별 평균 방문 횟수').setBackground('#d9ead3');
  sheet.getRange(3, 1, 1, VISIT_COLUMNS.length).setValues([VISIT_COLUMNS]).setBackground('#eeeeee');
  VISIT_COLUMNS.forEach((column, i) => {
    if (i) sheet.getRange(4, 1 + i, VISIT_PLACES.length, 1).setNumberFormat('0.0');
    sheet.setColumnWidth(1 + i, i ? 115 : 150);
  });
  sheet.getRange(4 + VISIT_PLACES.length, 2, 1, STAT_ACTS.length).setNumberFormat('0');
  sheet.getRange(SHOP_ROW, 1, 1, SHOP_COLUMNS.length).setFontWeight('bold').setBackground('#eeeeee');
  sheet.getRange(SHOP_ROW + 1, 2, 2, SHOP_COLUMNS.length - 1).setNumberFormat('@');
  sheet.getRange(TIER_ROW, 1, 1, 2).setFontWeight('bold').setBackground('#eeeeee');
  sheet.getRange(ANCIENT_ROW, 1).setFontWeight('bold').setBackground('#d9ead3');
  sheet.getRange(ANCIENT_ROW + 1, 1, 1, ANCIENT_COLUMNS.length).setFontWeight('bold').setBackground('#eeeeee');
  sheet.getRange(ANCIENT_ROW + 2, 1, sheet.getMaxRows() - ANCIENT_ROW - 1, ANCIENT_COLUMNS.length).setNumberFormat('@');
  ANCIENT_ACTS.forEach((names, b) => names.forEach((ancient, k) => sheet.getRange(ANCIENT_ROW + 2 + k * ANCIENT_HEIGHT, 1 + b * 2, 1, 2).setFontWeight('bold').setBackground('#dce6f5')));
  sheet.setColumnWidth(TIER_START - 1, 30);
  const tierCells = [sheet.getRange(TIER_ROW + 1, 1, TIERS.length, 1)];
  TIER_ACTS.forEach((act, b) => {
    const start = TIER_START + b * (TIER_COLUMNS.length + 1);
    sheet.getRange(2, start, 1, 2).setValues([['티어표', `${act}막 카드 보상`]]).setBackground('#d9ead3');
    sheet.getRange(3, start, 1, TIER_COLUMNS.length).setValues([TIER_COLUMNS]).setBackground('#eeeeee');
    TIER_COLUMNS.forEach((column, i) => {
      sheet.getRange(4, start + i, sheet.getMaxRows() - 3, 1).setNumberFormat(TIER_FORMATS[i]);
      sheet.setColumnWidth(start + i, TIER_WIDTHS[i]);
    });
    sheet.setColumnWidth(start + TIER_COLUMNS.length, 30);
    tierCells.push(sheet.getRange(4, start, sheet.getMaxRows() - 3, 1));
  });
  sheet.setConditionalFormatRules(TIERS.map(([tier, , color]) => SpreadsheetApp.newConditionalFormatRule().whenTextEqualTo(tier).setBackground(color).setBold(true).setRanges(tierCells).build()));
  STAT_KINDS.forEach(([, label], b) => {
    const start = STAT_START + b * (STAT_COLUMNS.length + 1);
    sheet.getRange(2, start).setValue(label).setBackground('#d9ead3');
    sheet.getRange(3, start, 1, STAT_COLUMNS.length).setValues([STAT_COLUMNS]).setBackground('#eeeeee');
    STAT_COLUMNS.forEach((column, i) => {
      sheet.getRange(4, start + i, sheet.getMaxRows() - 3, 1).setNumberFormat(STAT_FORMATS[i]);
      sheet.setColumnWidth(start + i, STAT_WIDTHS[i]);
    });
    if (b < STAT_KINDS.length - 1) sheet.setColumnWidth(start + STAT_COLUMNS.length, 30);
  });
  sheet.setFrozenRows(3);
  sheet.getRange(1, 1).setNote(note);
  sheet.getRange(2, 1).setNote(STAT_LAYOUT);
  SpreadsheetApp.flush();
  return sheet;
}

// 카드가 어느 캐릭터의 것인지. 게임 0.115.0의 카드 목록입니다. 새 카드가 나오면 여기에 이름을 더합니다.
// 타격과 수비는 캐릭터마다 있어 뺐습니다. 여기에 없는 카드는 소속이 빈칸입니다.
const CARD_OWNERS = {
  '사일': '가시 두르기/촉진제/정밀/곡예/아드레날린/잔상/예측/암살/공중제비/배신/잉크 칼날/검무/칼날 교향곡/흐릿함/탄성 플라스크/차오르는 독/불릿 타임/폭주/계산된 도박/망토와 단검/부식성 파도/조제/단검 분사/단검 투척/돌진/맹독/튕겨내기/구르기/메아리 참격/독 바르기/탈출구/전문성/들춰내기/희미해지기/칼날 부채/마무리/측면 공격/프레췌/재주넘기/회피/발놀림/대단원의 막/손기술/아지랑이/숨겨진 단검/무한의 검날/칼날 함정/선제 타격/다리 걸기/불쾌/설계의 대가/메멘토 모리/신기루/살해/무력화/악몽/유독 가스/발병/환영검/귀를 찢는 비명/일점 조준/독 찌르기/덮치기/정교한 베기/천적/예비/반사신경/도탄/구렁이의 형상/그림자 걸음/그림자 은신/꼬챙이/칼질/뱀 물기/비열함/스피드스터/강철의 폭풍/목 조르기/불의의 일격/진압/생존자/전략가/사냥/작업 도구/추적/범접 불가/비책/괜찮은 전략/유령의 형상',
  '아이언': '공격성/분노/전투장비/잿빛 타격/바리케이드/강타/전투 최면/맹화/피의 벽/사혈/몽둥이질/몸통 박치기/낙인/박살/정면 돌파/협박/불타는 조약/연쇄/잿불/거상/대화재/타락/핏빛 망토/악랄함/어둠의 포옹/악마의 형상/악마의 방패/해체/제압/전투의 북소리/악마의 눈/싸움 준비/포식/무감각/지옥불/덤벼라!/화염 장벽/잊힌 의식/파괴/박치기/지옥검무/혈류/저편의 울음소리/무적/지옥검/불바다/발화/철의 파동/절대적인 힘/저글링/난도질/심야/녹아내리는 주먹/불굴/제물/원투 펀치/광분/조약의 끝/완벽한 타격/갈취/폼멜 타격/원시의 힘/불의 심장/격노/광란/파열/기사회생/사전 타격/흘려보내기/악의/쇄도/화력 증폭/짓밟기/돌 갑옷/부메랑 칼날/탱커/도발/갈가리 찢기/난타/천둥/떨림/진정한 끈기/이중 타격/요지부동/무자비/어퍼컷/포악함/소용돌이',
  '디펙트': '적응형 타격/하나를 위한 모두/번개 구체/집중 공세/레이저 포인터/인지 편향/가속 이탈/부팅 과정/버퍼/증강/축전기/혼돈/배터리 충전/오한/후벼 파기/꽃샘추위/압축/컴파일 드라이버/그림자 소모/냉각재/냉정함/창의적인 인공지능/어둠/조각모음/에너자이저/이중 시전/메아리의 형상/에너지 폭주/야성/강행 돌파/대공포/밀집 타격/FTL/융합/유전 알고리즘/빙하/유리 공예/눈 할퀴기/틀어막기/우박 폭풍/나선 관통/동면/홀로그램/핫픽스/파괴광선/얼음 창/점화/모방 학습/순회/도약/피뢰침/반복/기계학습/유성 타격/모드 적용/추진 타격/다중 시전/Null/모두를 위한 하나/오버클럭/사중 시전/무지개/다시 시작/굴절/로켓 펀치/포집/긁어내기/그림자 방패/산산조각/신호 증폭/걷어내기/배기 장치/스피너/폭풍/서브루틴/찢기/임계 초과/광선 휩쓸기/동기화/합성/뇌우/테슬라 코일/벼락/고철을 보물로/터보/난동/동전기/백색 소음/파지직',
  '네크': '내세/밴시의 외침/역병 타격/호위/뼛조각/연명/매장/불협화음/석회화/공허의 부름/혼령 포획/정화/카운트다운/죽음의 무도/죽음의 행진/죽음 인도자/죽음의 문턱/쇠락/모독/반항/지연/권역/생명 삼키기/장송가/기력 흡수/추출/허상/종말의 날/쇠약의 손길/척결/두려움/가져와!/땅고르기/금지된 마도서/우정/경계 엿보기/무덤지기/무덤 폭발/매달기/출몰/하이파이브/부름/해골 군단/치사성/비애/비참함/강령의 극의/비관적인 맥박/정신 폭주/도망칠 수 없다/망각/서류 폭풍/분석/쑤시기/파수꾼/시선 유도/끌어내리기/부식/덜그럭대기/소생/수확/사신의 형상/강탈/진정한 오른팔/희생/징벌/조각 타격/강령회/경계 태세/분리/운명 공유/수의/덮쳐!/살점 재주/넘기기/영혼 폭풍/영혼 결속/파종/잿빛 혼령/격려/쥐어짜기/사신의 낫/때가 되었다/변형/불사/지하세계/풀어놓기/장막 관통자/위습',
  '리젠트': '정렬/무기고/별의 파동/재성형/물렀거라!/빅뱅/블랙홀/포격/보루/기쁨의 선물/천상의 권능/돌격!!/별의 아이/별의 망토/불가피한 충돌/혜성/정복자/별자리/수렴/우주적 무관심/불시착/초승달 창/지면 파쇄/어려운 결정/초토화/죽어가는 별/별똥별/필연적인 결과/용광로/감마 세례/빛 거두기/창세/희미한 빛/빛의 흐름/광채/막아라!!!/길잡이별/망치질 시간/천원돌파/패권/선조의 망치/비밀 상자/나는 무적이다/왕의 발차기/왕의 주먹/필사의 일격/네 주제를 알라/하사/달의 세례/그렇게 하라/권위 행사/유성우/군주의 시선/독백/중성자 방패/궤도/창백한 푸른 점/쳐내기/입자 벽/별무리/광자 베기/구상/창조의 기둥/예언/준항성/방출/검날 개선/반사/공진/성대한 도박/로열티/날 세우기/일곱 개의 별/빛나는 타격/태양의 타격/스펙트럼 이동/전투의 성과/우주 먼지/대령하라/초질량/검성/테라포밍/봉인된 왕좌/위대한 재련/가르침/독재/추앙/공허의 형상/전장의 생존자',
  '풀': '다 잘될 거야/괴로움/궁술/화살 찌르기/만개하는 사격/태양을 가리다/튀어오르기/활 후려치기/버팀목/분위기 띄우기/초 미늘/초 코러스/초 경화/초 키/초 가지/초 준비/코다/퇴비 제작/엄호 포화/딥 스트레칭/너 싫어/신성한 사격/황홀경/앙코르/권태/도취/합창/영웅적인 확보/폭발성 화살/개화/성장/화음 방패/묵직한 사격/숨겨진 뿌리/발목 사격/연마/농담/키 챈트/키 깡총/키 휴식/키 절/키 채찍질/목표 고정/얼빠진 사격/잃어버린 류트/자장가/선율 사격/모티프/애도의 일격/신비의 형상/못질/오늬/낙관/강렬한 기쁨/재빠른 사격/종지부/화살통/빗발치는 사격/이중 사격/수거/반복 사격/리듬 타격/헤집기/자기 비하/톱니 화살/으스대기/얼간이/고공 사격/노래의 길/비탄의 타격/안정된 마침/넘어간다/묘기 사격/조율/뽑아내기/격렬한 화음/독설/와 세례/와 초/와 초 키/와 망치/와 키/와 교향곡/와 휩쓸기/와 터치/휘파람 화살/잡아뜯기/야!/요가',
  '무색': '연금/임명/자동화/희망의 등불/두들겨 패기/너만 믿는다/사냥돌/재앙/재난/협력/어둠의 족쇄/발견/극적인 입장/엔트로피/평형/영원의 갑옷/고정시키기/능숙/주먹다짐/강철의 섬광/집단 공격/황금 도끼/탐욕의 손/숨겨진 보석/똘똘 뭉치기/성급함/가로막기/팔방미인/잭팟/때려눕히기/부양/전략의 천재/대혼란/흉내내기/정신 공격/내 반짝이들/향수/만물 절단/위풍당당/비상 단추/준비 시간/생산/연장/기량/순수/단결/쥐어뜯기/초조함/굴러가는 바위/집중 포화/휘갈김/비밀 기술/비밀 병기/탐색 타격/충격파/착수/책략/태그 팀/공/폭탄/포석/미래 예지/고동치는 도끼/궁극의 수비/궁극의 타격/난사',
  '이벤트': '풍요/신성/영체화/찬란한 불꽃/섀 급습/마름쇠/격돌/방해/이도류/계몽/참호/박멸/광란의 포식/불섀/Hello World/괴짜 과학/할퀴기/탈바꿈/강력한 방패/강력한 무기/니오우의 격분/압도/쪼기/되돌리기/안식/날뛰기/짓누르기/스택/고리형 강인함/염원/호각 불기',
};

// 고대의 존재가 누구인지는 내놓은 선택지로 알아냅니다. 게임 0.115.0의 목록입니다. 새 선택지가 나오면 여기에 이름을 더합니다.
const ANCIENT_GIFTS = {
  '니오우': '비전 두루마리/콰광 소라/낚싯대/황금 진주/만화경/납 문진/잃어버린 궤짝/대형 두루마리/니오우의 비탄/새로운 잎/약병 홀스터/정교한 가위/두루마리 상자/날개 달린 부츠/화산암/니오우의 호부/영양만점 굴/포맨더/소형 캡슐/석재 가습기/저주받은 진주/다우징 로드/묵직한 석판/대형 캡슐/나뭇잎 습포/니오우의 뼈 주사위/니오우의 희생/불안정한 가위/부드러운 머리칼/은 도가니',
  '오로바스': '전기 섀우/유리 눈/연금술 궤짝/유목/빛나는 진주/모래성/바다 유리/프리즘 보석/오로바스의 손/고대의 이빨',
  '파엘': '파엘의 발톱/파엘의 이빨/파엘의 종양/파엘의 군체/파엘의 살점/파엘의 뿔/파엘의 눈물/파엘의 날개/파엘의 눈/파엘의 혈액',
  '테즈카타라': '영양만점 수프/엄청 뜨거운 코코아/냠냠 쿠키/찌이인한 포옹/동화책/따뜻한 장갑/황금 나침반/호박 양초/장난감 상자/황금 인장',
  '다브': '먼지 쌓인 책/아스트롤라베/검은 별/방울/빈 새장/판도라의 상자/룬 피라미드/스네코의 눈/외형질/시시오도시/현자의 돌/벨벳 초커',
  '노누파이페': '축복받은 녹각/멋진 스카프/우아한 잎사귀/다이아몬드 왕관/모피 코트/반짝이/보석 상자/기분 나쁜 과일/인장 반지/아름다운 팔찌',
  '탄스': '클로/크로스보우/쇠몽둥이/고기 써는 칼/사이/가시 박힌 건틀릿/탄스의 호각/투척용 도끼/전투용 망치/삼단 부메랑',
  '바쿠': '피에 젖은 장미/속삭이는 귀걸이/바이올린/보존된 안개/말라비틀어진 발톱/기품 있는 망토/선택의 역설/오르골/귀족 양산/보석 박힌 가면',
};
