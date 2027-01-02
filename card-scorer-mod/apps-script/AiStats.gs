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
const TIER_COLUMNS = ['티어', '카드', '집은 비율', '집은/나온'];
const TIER_WIDTHS = [50, 140, 80, 80];
const TIER_FORMATS = ['@', '@', '0%', '@'];
// 이보다 적게 나온 카드는 우연일 수 있어 티어를 매기지 않고 맨 아래에 둡니다.
const TIER_MIN = 5;
const TIER_SKIP = '넘기기';
const TIER_START = VISIT_COLUMNS.length + 2;
const STAT_START = TIER_START + TIER_ACTS.length * (TIER_COLUMNS.length + 1);
// 그 아래 표: 상점에 들른 것 중 산 비율과 지운 비율
const SHOP_COLUMNS = ['상점에서', ...STAT_ACTS.map(part => part.title), '전체'];
const SHOP_ROW = 4 + VISIT_PLACES.length + 2;
const SHOP_REMOVAL = '카드 제거';
const TIER_ROW = SHOP_ROW + 4;
// 열 구성을 바꾸면 이 값도 바꿉니다. 예전 구성으로 만든 탭을 새로 그립니다.
const STAT_LAYOUT = '통계 구성 5';
// 끝난 판이 없어도 이만큼 지났으면 다시 셉니다.
const STAT_MINUTES = 10;

function refreshAiStats(name) {
  const source = findAiTab(name);
  if (!source) return;
  const { choices, results } = readAiSummaries(name);
  const visits = [...aiVisits(choices), Array(SHOP_COLUMNS.length).fill(''), SHOP_COLUMNS, ...aiShops(choices), [''], ...tierGuide()];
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

/** 막마다 카드 보상에서 본 카드의 [티어, 카드, 집은 비율, 집은/나온]. 많이 집는 순서입니다. */
function aiTiers(choices) {
  const units = statUnits(choices.filter(choice => choice.kind === '카드 보상'), '카드 보상');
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
    const few = card => card.shown < TIER_MIN;
    return [...cards.values()].sort((a, b) => few(a) - few(b) || rate(b) - rate(a) || b.shown - a.shown)
      .map(card => [few(card) ? '-' : TIERS.find(([, from]) => rate(card) >= from)[0], card.name, rate(card), `${card.taken}/${card.shown}`]);
  });
}

/** 티어를 나누는 기준을 적은 작은 표 */
function tierGuide() {
  return [['티어 기준', '집은 비율'], ...TIERS.map(([tier, from]) => [tier, from ? `${from * 100}% 이상` : '그 아래']), ['-', `${TIER_MIN}번 미만 나옴`]];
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
