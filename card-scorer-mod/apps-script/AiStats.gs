/**
 * 'ai사일런트통계' 탭: AI가 무엇을 먼저 고르는지 막별로 보여줍니다.
 * 비율은 (고른 횟수 / 나온 횟수)입니다. 새 기록이 올 때마다 통째로 다시 만들므로 이 탭에 직접 적은 내용은 지워집니다.
 */
const STAT_KINDS = [
  ['지도', '지도'], ['카드 보상', '카드 보상'], ['상점', '상인'], ['카드 강화', '카드 강화'], ['카드 제거', '카드 제거'], ['이벤트', '미지'], ['휴식', '휴식'],
];
const STAT_COLUMNS = ['고른 것', '1막', '2막', '3막', '전체 비율', '고른 횟수', '나온 횟수', '승률변화 평균', '고른 판 승률'];
const STAT_WIDTHS = [150, 100, 100, 100, 75, 75, 75, 85, 85];

function refreshAiStats(name) {
  const source = findAiTab(name);
  if (!source) return;
  const stats = aiStats(readAiRows(source));
  const width = STAT_KINDS.length * (STAT_COLUMNS.length + 1) - 1;
  const height = Math.max(1, ...stats.map(rows => rows.length));
  const sheet = aiStatsTab(name, width);
  const last = sheet.getLastRow();
  const missing = height + 3 - sheet.getMaxRows();
  if (missing > 0) sheet.insertRowsAfter(sheet.getMaxRows(), missing + 200);
  // 줄이 줄었을 때 예전 값이 남지 않도록 있던 줄까지 덮어씁니다.
  const grid = Array.from({ length: Math.max(height, last - 3) }, () => Array(width).fill(''));
  stats.forEach((rows, b) => rows.forEach((row, r) => row.forEach((value, c) => { grid[r][b * (STAT_COLUMNS.length + 1) + c] = value; })));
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

function aiStats(choices) {
  return STAT_KINDS.map(([kind]) => {
    const all = new Map();
    // 카드 보상에서는 강화된 카드(+)를 같은 카드로 셉니다.
    const plain = text => kind === '카드 보상' ? text.replace(/\+\d*$/, '') : text;
    for (const { cells } of choices.filter(choice => choice.kind === kind)) {
      const act = Number(String(cells['위치']).split('-')[0]);
      const offered = String(cells['선택지']).split(' / ').map(text => text.replace(/ -?\d+\.\d%$/, ''));
      const text = String(cells['고른 것']);
      const picked = new Set((offered.includes(text) ? [text] : text.split(', ')).map(plain));
      for (const option of new Set(offered.map(plain))) {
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
  if (isMine(sheet)) return sheet;
  const moved = book.getSheets().find(isMine);
  if (moved) return moved;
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
  STAT_KINDS.forEach(([, label], b) => {
    const start = b * (STAT_COLUMNS.length + 1) + 1;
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
  return sheet;
}
