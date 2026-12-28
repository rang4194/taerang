/**
 * 'ai사일런트통계' 탭: AI가 무엇을 먼저 고르는지 막별로 보여줍니다.
 * 비율은 (고른 횟수 / 나온 횟수)입니다. 새 기록이 올 때마다 통째로 다시 만들므로 이 탭에 직접 적은 내용은 지워집니다.
 */
const STAT_KINDS = [
  ['지도', '지도'], ['카드 보상', '카드 보상'], ['상점', '상인'], ['카드 강화', '카드 강화'], ['카드 제거', '카드 제거'], ['이벤트', '미지'], ['휴식', '휴식'],
];
const STAT_COLUMNS = ['고른 것', '1막', '2막', '3막', '전체 비율', '고른 횟수', '나온 횟수', '승률변화 평균', '고른 판 승률'];
const STAT_WIDTHS = [150, 100, 100, 100, 75, 75, 75, 85, 85];
// 맨 왼쪽 표: 막마다 평균 몇 번 갔는지. 그 막을 끝낸 판만 셉니다.
const VISIT_COLUMNS = ['가는 곳', '1막 평균', '2막 평균', '3막 평균', '세 막 합계'];
const VISIT_PLACES = ['적', '엘리트', '미지', '휴식', '상인', '보물'];
const STAT_START = VISIT_COLUMNS.length + 2;
// 열 구성을 바꾸면 이 값도 바꿉니다. 예전 구성으로 만든 탭을 새로 그립니다.
const STAT_LAYOUT = '통계 구성 2';

function refreshAiStats(name) {
  const source = findAiTab(name);
  if (!source) return;
  const choices = readAiRows(source);
  const visits = aiVisits(choices);
  const stats = aiStats(choices);
  const width = STAT_START - 1 + STAT_KINDS.length * (STAT_COLUMNS.length + 1) - 1;
  const height = Math.max(visits.length, ...stats.map(rows => rows.length));
  const sheet = aiStatsTab(name, width);
  const last = sheet.getLastRow();
  const missing = height + 3 - sheet.getMaxRows();
  if (missing > 0) sheet.insertRowsAfter(sheet.getMaxRows(), missing + 200);
  // 줄이 줄었을 때 예전 값이 남지 않도록 있던 줄까지 덮어씁니다.
  const grid = Array.from({ length: Math.max(height, last - 3) }, () => Array(width).fill(''));
  visits.forEach((row, r) => row.forEach((value, c) => { grid[r][c] = value; }));
  stats.forEach((rows, b) => rows.forEach((row, r) => row.forEach((value, c) => { grid[r][STAT_START - 1 + b * (STAT_COLUMNS.length + 1) + c] = value; })));
  sheet.getRange(4, 1, grid.length, width).setValues(grid);
  sheet.getRange(1, 1).setValue(`AI가 고른 비율 (고른 횟수/나온 횟수) · ${source.getRange(1, 1).getValue()}`);
}

/** AI 탭의 데이터를 선택 하나당 한 묶음으로 읽습니다. */
function readAiRows(sheet) {
  const count = sheet.getLastRow() - AI_FIRST_ROW + 1;
  if (count < 1) return [];
  const layout = aiLayout();
  const end = layout[layout.length - 1];
  const values = sheet.getRange(AI_FIRST_ROW, 1, count, end.start + end.columns.length - 1).getValues();
  const kinds = ['지도', '이벤트', null, '상점', null];
  const found = [];
  layout.forEach((block, b) => {
    for (const row of values) {
      const cells = Object.fromEntries(block.columns.map((title, i) => [title, row[block.start - 1 + i]]));
      if (cells['판 번호'] !== '') found.push({ kind: kinds[b] || cells['종류'], cells });
    }
  });
  return found;
}

/** 막마다 어떤 칸에 평균 몇 번 갔는지 셉니다. */
function aiVisits(choices) {
  const runs = new Map();
  for (const { kind, cells } of choices) {
    const spot = String(cells['위치']).match(/^(\d+)-(\d+) ?(.*)$/);
    if (!spot) continue;
    const [act, room, place] = [Number(spot[1]), Number(spot[2]), spot[3]];
    const id = cells['판 번호'];
    if (!runs.has(id)) runs.set(id, { won: false, acts: {} });
    const run = runs.get(id);
    run.won = run.won || cells['결과'] === '승리';
    const rooms = run.acts[act] = run.acts[act] || {};
    if (place) rooms[room] = place;
    // 다음 칸에서 고를 것이 없었으면 기록이 없으므로, 지도에서 고른 것으로 채웁니다.
    if (kind === '지도' && !rooms[room + 1]) rooms[room + 1] = String(cells['고른 것']);
  }
  const counts = [1, 2, 3].map(act => {
    const done = [...runs.values()].filter(run => run.acts[act] && (run.won || run.acts[act + 1])).map(run => visitedRooms(run.acts[act], act));
    return { done: done.length, of: place => done.reduce((sum, rooms) => sum + rooms.filter(name => name === place).length, 0) };
  });
  const rows = VISIT_PLACES.map(place => {
    const means = counts.map(count => count.done ? count.of(place) / count.done : '');
    return [place, ...means, means.includes('') ? '' : means.reduce((a, b) => a + b, 0)];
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

function aiStats(choices) {
  return STAT_KINDS.map(([kind]) => {
    const all = new Map();
    for (const { cells } of choices.filter(choice => choice.kind === kind)) {
      const act = Number(String(cells['위치']).split('-')[0]);
      const offered = String(cells['선택지']).split(' / ').map(text => text.replace(/ -?\d+\.\d%$/, ''));
      const text = String(cells['고른 것']);
      const picked = new Set((offered.includes(text) ? [text] : text.split(', ')));
      for (const option of new Set(offered)) {
        if (!all.has(option)) all.set(option, { option, shown: {}, taken: {}, gains: [], runs: new Map() });
        const item = all.get(option);
        item.shown[act] = (item.shown[act] || 0) + 1;
        if (!picked.has(option)) continue;
        item.taken[act] = (item.taken[act] || 0) + 1;
        if (cells['승률변화'] !== '') item.gains.push(Number(cells['승률변화']));
        if (['승리', '패배'].includes(cells['결과'])) item.runs.set(cells['판 번호'], cells['결과'] === '승리');
      }
    }
    const sum = counts => Object.values(counts).reduce((a, b) => a + b, 0);
    const rate = (taken, shown) => shown ? `${Math.round(taken / shown * 100)}% (${taken}/${shown})` : '';
    // 한두 번 나온 것이 맨 위로 오지 않도록, 적게 나온 것은 순서를 낮춰 잡습니다.
    const rank = item => (sum(item.taken) + 1) / (sum(item.shown) + 3);
    return [...all.values()].sort((a, b) => rank(b) - rank(a) || sum(b.shown) - sum(a.shown)).map(item => {
      const [taken, shown] = [sum(item.taken), sum(item.shown)];
      const wins = [...item.runs.values()];
      return [item.option, ...[1, 2, 3].map(act => rate(item.taken[act] || 0, item.shown[act] || 0)), taken / shown, taken, shown,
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
  if (!sheet) sheet = book.insertSheet(title, 1);

  if (width > sheet.getMaxColumns()) sheet.insertColumnsAfter(sheet.getMaxColumns(), width - sheet.getMaxColumns());
  sheet.getRange(1, 1, sheet.getMaxRows(), width).setHorizontalAlignment('center').setVerticalAlignment('middle').setWrapStrategy(SpreadsheetApp.WrapStrategy.CLIP);
  sheet.getRange(1, 1, 3, width).setFontWeight('bold');
  sheet.getRange(1, 1).setHorizontalAlignment('left').setWrapStrategy(SpreadsheetApp.WrapStrategy.OVERFLOW);
  sheet.getRange(2, 1).setValue('막별 평균 방문 횟수').setBackground('#d9ead3');
  sheet.getRange(3, 1, 1, VISIT_COLUMNS.length).setValues([VISIT_COLUMNS]).setBackground('#eeeeee');
  VISIT_COLUMNS.forEach((column, i) => {
    if (i) sheet.getRange(4, 1 + i, VISIT_PLACES.length, 1).setNumberFormat('0.0');
    sheet.setColumnWidth(1 + i, i ? 85 : 150);
  });
  sheet.getRange(4 + VISIT_PLACES.length, 2, 1, 3).setNumberFormat('0');
  sheet.setColumnWidth(STAT_START - 1, 30);
  STAT_KINDS.forEach(([, label], b) => {
    const start = STAT_START + b * (STAT_COLUMNS.length + 1);
    sheet.getRange(2, start).setValue(label).setBackground('#d9ead3');
    sheet.getRange(3, start, 1, STAT_COLUMNS.length).setValues([STAT_COLUMNS]).setBackground('#eeeeee');
    STAT_COLUMNS.forEach((column, i) => {
      const format = i < 4 ? '@' : i === 7 ? '0.00%' : i === 5 || i === 6 ? '0' : '0%';
      sheet.getRange(4, start + i, sheet.getMaxRows() - 3, 1).setNumberFormat(format);
      sheet.setColumnWidth(start + i, STAT_WIDTHS[i]);
    });
    if (b < STAT_KINDS.length - 1) sheet.setColumnWidth(start + STAT_COLUMNS.length, 30);
  });
  sheet.setFrozenRows(3);
  sheet.getRange(1, 1).setNote(note);
  sheet.getRange(2, 1).setNote(STAT_LAYOUT);
  return sheet;
}
