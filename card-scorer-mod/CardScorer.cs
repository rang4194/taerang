using System;
using System.Collections;
using System.Collections.Generic;
using System.Globalization;
using System.IO;
using System.Linq;
using System.Reflection;
using System.Text;
using System.Text.RegularExpressions;
using System.Threading.Tasks;
using Godot;
using MegaCrit.Sts2.Core.Combat;
using MegaCrit.Sts2.Core.Context;
using MegaCrit.Sts2.Core.Entities.Cards;
using MegaCrit.Sts2.Core.Entities.Players;
using MegaCrit.Sts2.Core.Entities.Potions;
using MegaCrit.Sts2.Core.Entities.Relics;
using MegaCrit.Sts2.Core.Helpers;
using MegaCrit.Sts2.Core.Modding;
using MegaCrit.Sts2.Core.Models;
using MegaCrit.Sts2.Core.Models.PotionPools;
using MegaCrit.Sts2.Core.Models.RelicPools;
using MegaCrit.Sts2.Core.Runs;
using MegaCrit.Sts2.Core.Saves;

namespace CardScorer;

// F8: runs AIow's own What-If once for every card of the current character and saves the results.
// Then it sends the saved scores to the user's own Apps Script (address in sheet-link.txt). Shift+F8 only sends again.
// Ctrl+F8: lists past runs of this character, swaps in the final deck of the chosen one, then takes each of its cards out and puts it back.
// Ctrl+Shift+F8: same deck, but adds every class card to it one at a time instead.
// Alt+F8: changes cards, relics, HP, gold and potions of the current run one at a time and compares how far each kind moves the win rate.
// Shift+Alt+F8: sends the choice log of the current run (ChoiceLog.cs). It is also sent by itself when the run ends.
// Ctrl+Alt+F8: turns the whole mod off or on again. It starts on every time the game starts.
// It only edits AIow's hypothetical deck. It never clicks a choice or changes the real run.
[ModInitializer("Initialize")]
public static partial class Entry
{
	private const BindingFlags Any = BindingFlags.Instance | BindingFlags.Static | BindingFlags.Public | BindingFlags.NonPublic;
	private const ulong CardTimeoutMs = 20000;

	private sealed record Job(string Id, CardModel? Card, bool Upgraded, object? State = null, string? Name = null, string Group = "", string Kind = "", string Text = "");
	private sealed record Measured(Job Job, float Before, float After);

	private sealed record PastDeck(RunHistory Run, RunHistoryPlayer Owner);

	private static readonly string OutDir = FindOutDir();
	private static readonly Queue<Job> jobs = new();
	private static readonly List<string> rows = new();

	private static Assembly? aiow;
	private static object? control;
	private static object? previous;
	private static object? asked;
	private static Job? job;
	private static ulong startedAt;
	private static ulong hideAt;
	private static int total;
	private static int failed;
	private static bool deckMode;
	private static bool addMode;
	private static bool ratioMode;
	private static readonly List<Measured> measured = new();
	private static float? fullDeck;
	private static PastDeck? chosen;
	private static CanvasLayer? picker;
	private const int MaxListed = 40;
	private static bool keyWasDown;
	private static bool off;
	private static Task<string>? sending;
	private static string character = "";
	private static string context = "";
	private static CanvasLayer? layer;
	private static Label? label;

	public static void Initialize()
	{
		if (Engine.GetMainLoop() is SceneTree tree)
		{
			tree.ProcessFrame += Tick;
			GD.Print("CardScorer ready: press F8 on a choice screen");
		}
		else
		{
			GD.PushWarning("CardScorer: no scene tree");
		}
	}

	private static void Tick()
	{
		try
		{
			LogTick();
			bool down = Input.IsKeyPressed(Key.F8);
			bool pressed = down && !keyWasDown;
			keyWasDown = down;
			if (pressed)
			{
				if (Input.IsKeyPressed(Key.Ctrl) && Input.IsKeyPressed(Key.Alt)) Toggle();
				else if (off) { }
				else if (picker != null) ClosePicker();
				else if (sending != null) { }
				else if (control == null && Input.IsKeyPressed(Key.Shift) && Input.IsKeyPressed(Key.Alt)) SendLog();
				else if (control == null && Input.IsKeyPressed(Key.Shift) && !Input.IsKeyPressed(Key.Ctrl)) Send();
				else if (control == null)
				{
					ratioMode = Input.IsKeyPressed(Key.Alt);
					addMode = Input.IsKeyPressed(Key.Shift);
					Start(deck: !ratioMode && Input.IsKeyPressed(Key.Ctrl));
				}
				else Stop("중단했어요. 저장하지 않았어요.");
			}
			if (sending is { IsCompleted: true } done)
			{
				sending = null;
				if (!done.IsCompletedSuccessfully) Say("시트 전송 실패: " + done.Exception!.GetBaseException().Message, 15);
				else if (!quiet) Say(done.Result, 15);
				quiet = false;
			}
			if (control != null) Step();
			else if (hideAt != 0 && Time.GetTicksMsec() > hideAt)
			{
				hideAt = 0;
				if (layer != null) layer.Visible = false;
			}
		}
		catch (Exception e)
		{
			GD.PushWarning("CardScorer: " + e);
			Stop("오류: " + (e.InnerException ?? e).Message);
		}
	}

	private static void Toggle()
	{
		off = !off;
		if (off)
		{
			if (picker != null) ClosePicker();
			if (control != null) Stop("");
			seenScreen = null;
			picking = null;
			picked.Clear();
		}
		Say(off ? "보조 모드 꺼짐 (Ctrl+Alt+F8: 켜기)" : "보조 모드 켜짐", 5);
	}

	// Documents\CardScorer, unless a link file already sits in the folder the first version used.
	private static string FindOutDir()
	{
		string first = Path.Combine(System.Environment.GetFolderPath(System.Environment.SpecialFolder.DesktopDirectory), "IF");
		return File.Exists(Path.Combine(first, "sheet-link.txt")) ? first : Path.Combine(System.Environment.GetFolderPath(System.Environment.SpecialFolder.MyDocuments), "CardScorer");
	}

	private static Type AiowType(string name) => aiow!.GetType(name, throwOnError: true)!;

	private static object? Get(object target, string name)
	{
		Type type = target.GetType();
		PropertyInfo? property = type.GetProperty(name, Any);
		if (property != null) return property.GetValue(target);
		FieldInfo field = type.GetField(name, Any) ?? throw new MissingMemberException(type.Name, name);
		return field.GetValue(target);
	}

	private static void Start(bool deck, PastDeck? past = null)
	{
		aiow = AppDomain.CurrentDomain.GetAssemblies().FirstOrDefault(a => a.GetName().Name == "AIow");
		if (aiow == null) { Say("AIow 모드가 켜져 있지 않아요.", 6); return; }

		RunState? run = RunManager.Instance is { IsInProgress: true } manager ? manager.DebugOnlyGetState() : null;
		Player? me = run != null ? LocalContext.GetMe(run) : null;
		object? session = AiowType("Sts2AiMod.ModEntry").GetField("session", Any)!.GetValue(null);
		if (run == null || me == null || session == null) { Say("판을 시작한 뒤 눌러 주세요.", 6); return; }
		if (run.Players.Count != 1) { Say("혼자 하는 판에서만 돼요.", 6); return; }
		if (CombatManager.Instance.IsInProgress) { Say("전투 중에는 잴 수 없어요.", 6); return; }

		character = me.Character.Id.Entry;
		jobs.Clear();
		rows.Clear();
		failed = 0;
		deckMode = deck;
		if (ratioMode)
		{
			QueueRatio(run, me);
			control = Get(session, "whatIf");
			previous = Get(control!, "State");
			Next();
			return;
		}
		if (deck)
		{
			if (past == null) { ShowPicker(me); return; }
			if (!QueueDeck(run, me, past)) return;
			control = Get(session, "whatIf");
			previous = Get(control!, "State");
			Next();
			return;
		}
		foreach (Job card in ClassCards(me)) jobs.Enqueue(card);
		total = jobs.Count;
		context = $"캐릭터 {character}, 승천 {run.AscensionLevel}, 층 {run.TotalFloor}, 체력 {me.Creature.CurrentHp}/{me.Creature.MaxHp}, 골드 {me.Gold}\n"
			+ "덱: " + string.Join(", ", me.Deck.Cards.Select(Title).GroupBy(t => t).Select(g => g.Count() > 1 ? $"{g.Key} x{g.Count()}" : g.Key));

		control = Get(session, "whatIf");
		previous = Get(control!, "State");
		Next();
	}

	private static IEnumerable<Job> ClassCards(Player me)
	{
		var catalog = (IEnumerable)AiowType("Sts2AiMod.WhatIfCards").GetMethod("Catalog", Any)!.Invoke(null, new object[] { me.Character })!;
		foreach (object entry in catalog)
		{
			if ((int)Get(entry, "Group")! != 0) continue;
			var card = (CardModel)Get(entry, "Card")!;
			yield return new Job(card.Id.Entry, card, false);
			if (card.MaxUpgradeLevel > 0) yield return new Job(card.Id.Entry, card, true);
		}
	}

	private static object NewState(params (string Name, object Value)[] edits)
	{
		Type type = AiowType("Sts2Headless.WhatIfState");
		object state = Activator.CreateInstance(type, nonPublic: true)!;
		foreach (var (name, value) in edits) type.GetProperty(name, Any)!.SetValue(state, value);
		return state;
	}

	private static void QueueRatio(RunState run, Player me)
	{
		measured.Clear();
		Type cards = AiowType("Sts2AiMod.WhatIfCards");
		CardModel Copy(CardModel card) => (CardModel)cards.GetMethod("Copy", Any)!.Invoke(null, new object[] { card, false })!;
		void Add(string group, string kind, string id, string name, string text, object? state)
		{
			// An edit that changes nothing never gets an answer from AIow.
			if (state != null && (bool)Get(state, "IsActive")!) jobs.Enqueue(new Job(id, null, false, state, name, group, kind, text));
		}
		string Text(CardModel card) => Clean(card.GetDescriptionForPile(PileType.None));

		foreach (Job entry in ClassCards(me).Where(j => !j.Upgraded))
		{
			CardModel card = Copy(entry.Card!);
			Add("카드", "카드 추가", entry.Id, Title(card), Text(card), NewState(("AddedDeckCard", card)));
		}
		foreach (CardModel card in me.Deck.Cards.GroupBy(c => (c.Id, c.CurrentUpgradeLevel, c.Enchantment?.Id)).Select(g => g.First()))
		{
			Add("카드", "카드 제거", card.Id.Entry, Title(card), Text(card), NewState(("RemovedDeckCard", card)));
			if (cards.GetMethod("Upgraded", Any)!.Invoke(null, new object[] { card }) is CardModel better)
				Add("카드", "카드 강화", card.Id.Entry, Title(better), Text(better), NewState(("RemovedDeckCard", card), ("AddedDeckCard", better), ("UpgradeInPlace", true)));
		}

		// AIow builds these itself, so pickup effects such as extra max HP count too. It returns null for what it cannot predict.
		Type effect = AiowType("Sts2AiMod.ChoiceEffects+Effect");
		object? Gain(string method, params object?[] args)
		{
			try
			{
				object change = Activator.CreateInstance(effect, Any, null, new object[] { me }, null)!;
				effect.GetMethod(method, Any)!.Invoke(change, args);
				return effect.GetMethod("State", Any)!.Invoke(change, null);
			}
			catch (TargetInvocationException e)
			{
				GD.PushWarning($"CardScorer: {method} {args[0]} skipped: {e.InnerException?.Message}");
				return null;
			}
		}
		foreach (RelicModel relic in me.Character.RelicPool.AllRelics.Concat(ModelDb.RelicPool<SharedRelicPool>().AllRelics).DistinctBy(r => r.Id))
		{
			if (relic.Rarity is not (RelicRarity.Common or RelicRarity.Uncommon or RelicRarity.Rare or RelicRarity.Shop)) continue;
			if (me.Relics.Any(r => r.Id == relic.Id) || !relic.IsAllowed(run)) continue;
			Add("유물", "유물 추가", relic.Id.Entry, Clean(relic.Title.GetFormattedText()), "", Gain("AddRelic", relic, null));
		}
		if (me.HasOpenPotionSlots)
		{
			foreach (PotionModel potion in me.Character.PotionPool.AllPotions.Concat(ModelDb.PotionPool<SharedPotionPool>().AllPotions).DistinctBy(p => p.Id))
			{
				if (potion.Rarity is not (PotionRarity.Common or PotionRarity.Uncommon or PotionRarity.Rare)) continue;
				Add("포션", "포션 추가", potion.Id.Entry, Clean(potion.Title.GetFormattedText()), "", Gain("AddPotion", potion));
			}
		}

		int hp = me.Creature.CurrentHp, max = me.Creature.MaxHp;
		foreach (int step in new[] { -10, 10 })
		{
			if (hp + step >= 1 && hp + step <= max) Add("체력", "체력 변화", "HP", $"체력 {step:+0;-0}", $"{hp} → {hp + step}", NewState(("DeltaHp", step)));
			if (max + step >= 1) Add("체력", "최대 체력 변화", "MAX_HP", $"최대 체력 {step:+0;-0}", $"{max} → {max + step}", NewState(("DeltaMaxHp", step)));
			int gold = step * 5;
			if (me.Gold + gold >= 0) Add("골드", "골드 변화", "GOLD", $"골드 {gold:+0;-0}", $"{me.Gold} → {me.Gold + gold}", NewState(("DeltaGold", gold)));
		}
		total = jobs.Count;
		context = $"캐릭터 {character}, 승천 {run.AscensionLevel}, 층 {run.TotalFloor}, 체력 {hp}/{max}, 골드 {me.Gold}, 덱 {me.Deck.Cards.Count()}장, 유물 {me.Relics.Count()}개";
	}

	// Share = how far one change of a group moves the win rate on average, divided by the sum over all groups.
	// Kinds inside a group count equally, so 86 added cards do not drown out a handful of upgrades.
	private static void FinishRatio()
	{
		if (measured.Count == 0) { Stop("잰 값이 없어요. 저장하지 않았어요."); return; }
		static double Move(Measured m) => Math.Abs(m.After - m.Before) * 100.0;
		static string Points(double value) => value.ToString("0.00", CultureInfo.InvariantCulture) + "%p";
		var groups = measured.GroupBy(m => m.Job.Group).Select(g =>
		{
			var kinds = g.GroupBy(m => m.Job.Kind).Select(k => (Name: k.Key, Count: k.Count(), Mean: k.Average(Move), Max: k.Max(Move))).ToList();
			return (Name: g.Key, Mean: kinds.Average(k => k.Mean), Text: string.Join(" / ", kinds.Select(k => $"{k.Name} {k.Count}개: 평균 {Points(k.Mean)}, 최대 {Points(k.Max)}")));
		}).OrderByDescending(g => g.Mean).ToList();
		double sum = groups.Sum(g => g.Mean);
		rows.Clear();
		foreach (var g in groups)
			rows.Add(string.Join("\t", character, "RATIO", "0", $"[비율] {g.Name}", $"한 번 바꿀 때 평균 {Points(g.Mean)} 움직임 ({g.Text})", "0.000", (sum > 0 ? g.Mean / sum * 100.0 : 0).ToString("0.000", CultureInfo.InvariantCulture)));
		foreach (Measured m in measured.OrderByDescending(m => m.After - m.Before))
			rows.Add(string.Join("\t", character, m.Job.Id, "0", $"{m.Job.Kind}: {m.Job.Name}", m.Job.Text, Percent(m.Before), Percent(m.After)));
		SaveAndSend($"ratio-{character}-{DateTime.Now:yyyyMMdd-HHmm}", $"{DateTime.Now:yy-MM-dd HH.mm} 비율");
	}

	// Every live card is replaced and the rest added, so AIow sees exactly the target deck. The real deck stays as it is.
	private static bool QueueDeck(RunState run, Player me, PastDeck past)
	{
		RunHistory history = past.Run;
		RunHistoryPlayer owner = past.Owner;
		if (owner.Character != me.Character.Id) { Say("고른 판과 지금 판의 캐릭터가 달라요.", 6); return false; }
		List<CardModel> deck = owner.Deck.Select(CardModel.FromSerializable).ToList();
		List<CardModel> live = me.Deck.Cards.ToList();
		if (deck.Count - (addMode ? 0 : 1) < live.Count) { Say("지금 덱이 비교할 덱보다 커서 바꿔 넣을 수 없어요. 새 판 첫 화면에서 눌러 주세요.", 8); return false; }

		chosen = past;
		fullDeck = null;
		jobs.Enqueue(new Job("FULL_DECK", null, false, DeckState(live, deck)));
		if (!addMode)
		{
			foreach (var same in deck.GroupBy(c => (c.Id, c.CurrentUpgradeLevel, c.Enchantment?.Id)))
			{
				CardModel gone = same.First();
				string name = Title(gone) + (gone.Enchantment != null ? " (인챈트)" : "") + (same.Count() > 1 ? $" ({same.Count()}장 중 1장)" : "");
				jobs.Enqueue(new Job(gone.Id.Entry, gone, gone.IsUpgraded, DeckState(live, deck.Where(c => !ReferenceEquals(c, gone)).ToList()), name));
			}
		}
		else foreach (Job added in ClassCards(me))
		{
			CardModel card = (CardModel)AiowType("Sts2AiMod.WhatIfCards").GetMethod("Copy", Any)!.Invoke(null, new object[] { added.Card!, added.Upgraded })!;
			jobs.Enqueue(added with { Card = card, State = DeckState(live, deck.Append(card).ToList()) });
		}
		total = jobs.Count;
		context = (addMode ? "직업 카드를 한 장씩 추가" : "덱에 있던 카드를 한 장씩 뺐다가 다시 넣기 (before = 뺀 상태, after = 전체 덱)") + "\n" + $"비교한 판: {DateTimeOffset.FromUnixTimeSeconds(history.StartTime).LocalDateTime:yyyy-MM-dd HH:mm} 시작, 승천 {history.Ascension}, {history.Players.Count}인, 덱 {deck.Count}장\n"
			+ $"계산한 화면: 캐릭터 {character}, 승천 {run.AscensionLevel}, 층 {run.TotalFloor}, 체력 {me.Creature.CurrentHp}/{me.Creature.MaxHp}, 골드 {me.Gold}, 유물 {string.Join(", ", me.Relics.Select(r => r.Id.Entry))}";
		return true;
	}

	private static string Describe(PastDeck past)
	{
		RunHistory run = past.Run;
		string when = DateTimeOffset.FromUnixTimeSeconds(run.StartTime).LocalDateTime.ToString("yy-MM-dd HH.mm", CultureInfo.InvariantCulture);
		string result = run.Win ? "승리" : run.WasAbandoned ? "중단" : "패배";
		return $"{when} {run.Players.Count}인 승천{run.Ascension} {run.MapPointHistory.Sum(act => act.Count)}층 {result} 덱{past.Owner.Deck.Count()}장";
	}

	// A mouse-only list. It covers the whole screen, so a click never reaches the real choice behind it.
	private static void ShowPicker(Player me)
	{
		int least = me.Deck.Cards.Count() + (addMode ? 0 : 1);
		var found = new List<PastDeck>();
		foreach (string name in SaveManager.Instance.GetAllRunHistoryNames().OrderByDescending(n => long.TryParse(Path.GetFileNameWithoutExtension(n), out long at) ? at : 0))
		{
			if (found.Count >= MaxListed) break;
			RunHistory? run = SaveManager.Instance.LoadRunHistory(name).SaveData;
			if (run == null) continue;
			found.AddRange(run.Players.Where(p => p.Character == me.Character.Id && p.Deck.Count() >= least).Select(p => new PastDeck(run, p)));
		}
		if (found.Count == 0) { Say("이 캐릭터로 한 판 기록이 없어요.", 8); return; }

		picker = new CanvasLayer { Layer = 125 };
		var shade = new ColorRect { Color = new Color(0f, 0f, 0f, 0.8f), MouseFilter = Control.MouseFilterEnum.Stop };
		shade.SetAnchorsPreset(Control.LayoutPreset.FullRect);
		picker.AddChild(shade);
		var box = new VBoxContainer();
		box.SetAnchorsPreset(Control.LayoutPreset.FullRect);
		box.OffsetLeft = 300f;
		box.OffsetTop = 90f;
		box.OffsetRight = -300f;
		box.OffsetBottom = -90f;
		shade.AddChild(box);
		var title = new Label { Text = $"{CharacterName(me.Character.Id.Entry)}: {(addMode ? "카드를 추가해 볼" : "덱 카드를 한 장씩 뺐다 넣어볼")} 판을 고르세요  (F8: 닫기)" };
		title.AddThemeFontSizeOverride("font_size", 30);
		box.AddChild(title);
		var scroll = new ScrollContainer { SizeFlagsVertical = Control.SizeFlags.ExpandFill, HorizontalScrollMode = ScrollContainer.ScrollMode.Disabled };
		box.AddChild(scroll);
		var list = new VBoxContainer { SizeFlagsHorizontal = Control.SizeFlags.ExpandFill };
		scroll.AddChild(list);
		foreach (PastDeck past in found) list.AddChild(PickerButton(Describe(past), () => Start(deck: true, past)));
		box.AddChild(PickerButton("닫기", () => { }));
		((SceneTree)Engine.GetMainLoop()).Root.AddChild(picker);
	}

	private static Button PickerButton(string text, Action chosenAction)
	{
		var button = new Button { Text = text, Alignment = HorizontalAlignment.Left, FocusMode = Control.FocusModeEnum.None, CustomMinimumSize = new Vector2(0f, 48f) };
		button.AddThemeFontSizeOverride("font_size", 24);
		button.Pressed += () =>
		{
			ClosePicker();
			try { chosenAction(); }
			catch (Exception e)
			{
				GD.PushWarning("CardScorer: " + e);
				Stop("오류: " + (e.InnerException ?? e).Message);
			}
		};
		return button;
	}

	private static void ClosePicker()
	{
		if (picker != null && GodotObject.IsInstanceValid(picker)) picker.QueueFree();
		picker = null;
	}

	private static object DeckState(List<CardModel> live, List<CardModel> deck)
	{
		Type type = AiowType("Sts2Headless.WhatIfState");
		object state = Activator.CreateInstance(type, nonPublic: true)!;
		type.GetProperty("ReplacedDeckCards", Any)!.SetValue(state, live.Zip(deck, (old, card) => (old, card)).ToList());
		type.GetProperty("AddedDeckCards", Any)!.SetValue(state, deck.Skip(live.Count).ToList());
		return state;
	}

	private static void Next()
	{
		if (!jobs.TryDequeue(out job)) { if (ratioMode) FinishRatio(); else if (deckMode) FinishDeck(); else Finish(); return; }
		if (ratioMode)
		{
			asked = job.State!;
			SetState(asked);
			startedAt = Time.GetTicksMsec();
			Say($"비율 재는 중 {total - jobs.Count}/{total}  {job.Kind}: {job.Name}   (F8: 중단)", 0);
			return;
		}
		if (deckMode)
		{
			asked = job.State!;
			SetState(asked);
			startedAt = Time.GetTicksMsec();
			Say($"{(addMode ? "고른 덱에 한 장씩 추가하는 중" : "덱 카드를 한 장씩 뺐다 넣는 중")} {total - jobs.Count}/{total}  {(job.Card != null ? Title(job.Card) : "전체 덱")}   (F8: 중단)", 0);
			return;
		}
		var copy = AiowType("Sts2AiMod.WhatIfCards").GetMethod("Copy", Any)!.Invoke(null, new object[] { job.Card!, job.Upgraded });
		job = job with { Card = (CardModel)copy! };
		Type stateType = AiowType("Sts2Headless.WhatIfState");
		asked = Activator.CreateInstance(stateType, nonPublic: true)!;
		stateType.GetProperty("AddedDeckCard", Any)!.SetValue(asked, job.Card);
		SetState(asked);
		startedAt = Time.GetTicksMsec();
		Say($"카드 점수 계산 중 {total - jobs.Count}/{total}  {Title(job.Card)}   (F8: 중단)", 0);
	}

	private static void SetState(object state) => control!.GetType().GetMethod("Set", Any)!.Invoke(control, new[] { state });

	private static void Step()
	{
		object state = Get(control!, "State")!;
		if (!ReferenceEquals(state, asked))
		{
			Stop("판이나 What-If가 바뀌어서 멈췄어요. 저장하지 않았어요.", restore: false);
			return;
		}
		object report = Get(control!, "Report")!;
		string phase = Get(report, "Phase")!.ToString()!;
		if (phase == "Ready")
		{
			Record((float)Get(report, "Before")!, (float)Get(report, "After")!);
			Next();
		}
		else if (phase == "NoDecision" && !(ratioMode && measured.Count > 0)) Stop("이 화면에는 비교할 선택이 없어요. 선택 화면에서 눌러 주세요.");
		else if (phase is "Failed" or "NoDecision" || Time.GetTicksMsec() - startedAt > CardTimeoutMs)
		{
			failed++;
			GD.PushWarning($"CardScorer: no result for {job!.Id} upgraded={job.Upgraded} phase={phase}");
			Record(null, null);
			Next();
		}
	}

	private static void Record(float? before, float? after)
	{
		if (ratioMode)
		{
			if (before is { } from && after is { } to) measured.Add(new Measured(job!, from, to));
			return;
		}
		if (deckMode && job!.Card == null) { fullDeck = after; return; }
		if (deckMode) (before, after) = addMode || after == null ? (fullDeck, after) : (after, fullDeck);
		CardModel card = job!.Card!;
		string text = Clean(card.GetDescriptionForPile(PileType.None));
		rows.Add(string.Join("\t", character, job.Id, job.Upgraded ? "1" : "0", job.Name ?? Clean(card.Title), text, Percent(before), Percent(after)));
	}

	private static string Percent(float? value) => value is { } v ? (v * 100.0).ToString("0.000", CultureInfo.InvariantCulture) : "";

	private static string Title(CardModel card) => Clean(card.Title);

	private static string Clean(string text) => Regex.Replace(Regex.Replace(text, @"\[img[^\]]*\].*?\[/img\]", "◆").StripBbCode(), @"\s+", " ").Trim();

	private static void Finish()
	{
		Directory.CreateDirectory(OutDir);
		var utf8 = new UTF8Encoding(encoderShouldEmitUTF8Identifier: true);
		File.WriteAllText(Path.Combine(OutDir, $"scores-{character}.tsv"), "character\tid\tupgraded\tname\teffect\tbefore\tafter\n" + string.Join("\n", rows) + "\n", utf8);
		File.WriteAllText(Path.Combine(OutDir, $"scores-{character}-context.txt"), context + "\n", utf8);

		Stop($"{total - failed}/{total}개 저장 완료.");
		Send();
	}

	// Win-rate change of a result row; rows without a result go last.
	private static double Change(string row)
	{
		string[] c = row.Split((char)9);
		return c[5].Length > 0 && c[6].Length > 0 ? double.Parse(c[6], CultureInfo.InvariantCulture) - double.Parse(c[5], CultureInfo.InvariantCulture) : double.MinValue;
	}

	private static void FinishDeck()
	{
		if (fullDeck == null) { Stop("전체 덱 승률을 계산하지 못했어요. 저장하지 않았어요."); return; }
		// rows: character id upgraded name effect before after
		List<string> sorted = rows.OrderByDescending(Change).ToList();
		rows.Clear();
		rows.AddRange(sorted);
		SaveAndSend($"{(addMode ? "deck-add" : "deck-cards")}-{character}-{chosen!.Run.StartTime}", Describe(chosen) + (addMode ? " 추가" : " 덱카드"));
	}

	private static void SaveAndSend(string file, string tab)
	{
		var body = rows.Select(r => r.Split((char)9)).Select(c => string.Join("\t", CharacterName(c[0]), c[3], c[4], Fraction(c[5]), Fraction(c[6]))).ToList();
		Directory.CreateDirectory(OutDir);
		var utf8 = new UTF8Encoding(encoderShouldEmitUTF8Identifier: true);
		File.WriteAllText(Path.Combine(OutDir, file + ".tsv"), "character\tid\tupgraded\tname\teffect\tbefore\tafter\n" + string.Join("\n", rows) + "\n", utf8);
		File.WriteAllText(Path.Combine(OutDir, file + "-context.txt"), context + "\n", utf8);
		DisplayServer.ClipboardSet("\t캐릭터\t카드\t효과\t구분\t승률변화\t기준 승률\t넣은 뒤 승률\n" + string.Join("\n", body.Select((line, i) =>
		{
			string[] c = line.Split((char)9);
			return string.Join("\t", "", c[0], c[1], c[2], "", c[4].Length > 0 ? $"=H{i + 2}-G{i + 2}" : "", c[3], c[4]);
		})));
		Stop($"{total - failed}/{total}개 계산 완료.");
		if (Link() is not { } link) { Say("계산 완료. 빈 탭의 A1에 Ctrl+V 하세요.", 15); return; }
		Say("새 탭으로 보내는 중...", 0);
		string head = "DECK\t" + link.Key, label = "\t" + tab, table = "\n" + string.Join("\n", body);
		sending = Task.Run(async () =>
		{
			try
			{
				try { return "새 탭: " + await Post(link.Url, head + label + table).ConfigureAwait(false); }
				// A script deployed before run names existed rejects the extra field without writing anything.
				catch (InvalidOperationException e) when (e.Message.Contains("열쇠")) { return "새 탭: " + await Post(link.Url, head + table).ConfigureAwait(false); }
			}
			catch (Exception e) { throw new InvalidOperationException(e.Message + "  (빈 탭의 A1에 Ctrl+V로 넣을 수 있어요)"); }
		});
	}

	private static (string Url, string Key)? Link()
	{
		string path = Path.Combine(OutDir, "sheet-link.txt");
		string[] lines = File.Exists(path) ? File.ReadAllLines(path).Select(l => l.Trim()).Where(l => l.Length > 0).ToArray() : Array.Empty<string>();
		return lines.Length >= 2 && lines[0].StartsWith("https://script.google.com/macros/s/", StringComparison.Ordinal) && lines[0].EndsWith("/exec", StringComparison.Ordinal) ? (lines[0], lines[1]) : null;
	}

	private static void Send()
	{
		if (Link() is not { } link)
		{
			Say("점수를 저장했어요. sheet-link.txt에 웹앱 주소를 넣고 Shift+F8을 누르면 시트로 보내요.", 15);
			return;
		}
		var body = new StringBuilder(link.Key);
		int count = 0;
		foreach (string file in Directory.GetFiles(OutDir, "scores-*.tsv").OrderBy(f => f, StringComparer.Ordinal))
		{
			foreach (string line in File.ReadAllLines(file).Skip(1).Where(l => l.Length > 0))
			{
				string[] c = line.Split('\t');
				body.Append('\n').Append(string.Join("\t", CharacterName(c[0]), c[3], c[4], Fraction(c[5]), Fraction(c[6])));
				count++;
			}
		}
		if (count == 0) { Say("보낼 점수가 없어요. F8로 먼저 계산해 주세요.", 8); return; }
		Say($"시트로 {count}개 보내는 중...", 0);
		string url = link.Url, text = body.ToString();
		sending = Task.Run(() => Post(url, text));
	}

	private static async Task<string> Post(string url, string text)
	{
		using var client = new System.Net.Http.HttpClient { Timeout = TimeSpan.FromSeconds(90) };
		using var content = new System.Net.Http.StringContent(text, Encoding.UTF8, "text/plain");
		using var response = await client.PostAsync(url, content).ConfigureAwait(false);
		string reply = (await response.Content.ReadAsStringAsync().ConfigureAwait(false)).Trim();
		if (reply.StartsWith("OK ", StringComparison.Ordinal)) return $"시트에 {reply[3..]}개 기입 완료.";
		if (reply.StartsWith("ERR ", StringComparison.Ordinal)) throw new InvalidOperationException(reply[4..]);
		throw new InvalidOperationException($"웹앱 응답이 이상해요 (HTTP {(int)response.StatusCode}). 배포 설정을 확인해 주세요.");
	}

	private static string Fraction(string percent) => percent.Length == 0 ? "" : (decimal.Parse(percent, CultureInfo.InvariantCulture) / 100m).ToString(CultureInfo.InvariantCulture);

	private static string CharacterName(string id) => id switch
	{
		"SILENT" => "사일런트",
		"NECROBINDER" => "네크로바인더",
		"IRONCLAD" => "아이언클래드",
		"DEFECT" => "디펙트",
		"REGENT" => "리젠트",
		_ => id
	};

	private static void Stop(string message, bool restore = true, int seconds = 8)
	{
		object? was = control;
		try
		{
			if (restore && was != null && previous != null) SetState(previous);
		}
		catch (Exception e)
		{
			GD.PushWarning("CardScorer restore: " + e.Message);
		}
		control = null;
		previous = null;
		asked = null;
		job = null;
		jobs.Clear();
		Say(message, seconds);
	}

	private static void Say(string text, int seconds)
	{
		if (layer == null || !GodotObject.IsInstanceValid(layer))
		{
			layer = new CanvasLayer { Layer = 120 };
			label = new Label { Position = new Vector2(40f, 150f), MouseFilter = Control.MouseFilterEnum.Ignore };
			label.AddThemeFontSizeOverride("font_size", 26);
			label.AddThemeColorOverride("font_outline_color", Colors.Black);
			label.AddThemeConstantOverride("outline_size", 8);
			layer.AddChild(label);
			((SceneTree)Engine.GetMainLoop()).Root.AddChild(layer);
		}
		label!.Text = text;
		layer.Visible = true;
		hideAt = seconds > 0 ? Time.GetTicksMsec() + (ulong)seconds * 1000 : 0;
	}
}
