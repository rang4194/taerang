using System;
using System.Collections;
using System.Collections.Generic;
using System.Linq;
using System.Reflection;
using System.Threading.Tasks;
using Godot;
using MegaCrit.Sts2.Core.Combat;
using MegaCrit.Sts2.Core.Context;
using MegaCrit.Sts2.Core.Entities.Players;
using MegaCrit.Sts2.Core.Map;
using MegaCrit.Sts2.Core.Models;
using MegaCrit.Sts2.Core.Nodes.GodotExtensions;
using MegaCrit.Sts2.Core.Runs;

namespace CardScorer;

// Choice log: while the user (or AIow's AI play) plays, every non-combat choice is written down with the win rate
// AIow computed for each option and the option that was taken. The values are read from AIow's memory, not the screen.
// AIow skips the per-option win rates during its AI play, so this turns them on there and lets the AI wait for them briefly.
public static partial class Entry
{
	private const ulong HoldMs = 3000;
	private const ulong SettleMs = 1500;

	private sealed record Option(string Name, float? Win, float Share, bool Skip, object Handle, CardModel? Card, int Level, object? Enchantment);
	private sealed record Choice(object Root, string Kind, float Base, List<Option> Options, string Seed, string Character, int Floor, int Hp, int MaxHp, int Gold, int Deck, int Relics, int Ascension, string Mode, string Place, string Act1, Held Held);

	private static object? seenSession, seenScreen, seenResult, seenRequest, loggedRequest, heldRequest;
	private static RunState? seenRun;
	private static ulong heldSince;
	private static bool aiActing;
	private static Choice? acting;
	private static Choice? picking;
	private static readonly HashSet<CardModel> picked = new();
	private static bool pickedByAi;
	private static ulong pickGoneAt;
	private static string? unsentSeed;
	private static ulong nextLogCheck;
	private static int unsentFloor;
	private static bool aiLog = true;

	private static void AfterPanel(object __instance, object[] __args) => Safely(() =>
	{
		if (off) return;
		// Screen screen, ModelInfo model, RunState state, InferenceResult result
		if (CombatManager.Instance.IsInProgress) { seenScreen = null; return; }
		seenSession = __instance;
		seenScreen = __args[0];
		seenRun = (RunState)__args[2];
		seenResult = __args[3];
		seenRequest = Get(__instance, "requested");
		object screen = Get(seenScreen!, "Context")!;
		if (Get(screen, "Screen")!.ToString() != "CardSelect") return;
		object root = Get(seenScreen!, "Root")!;
		if (picking != null && !ReferenceEquals(picking.Root, root)) FinishPick();
		if (picking == null)
		{
			// Clicks left over from a screen that was never ranked do not belong to this one.
			picked.Clear();
			pickedByAi = false;
		}
		// Once a card is selected AIow ranks what is left, so the values from before the first selection are kept.
		bool untouched = Get(screen, "SelectedIndices") is not ICollection { Count: > 0 } && picked.Count == 0;
		if (picking == null || untouched) picking = Snapshot();
	});

	private static bool inMapHints;

	private static bool HintsOn() => (bool)AiowType("Sts2AiMod.ModSettings").GetProperty("EnableHighlight", Any)!.GetValue(null)!;

	// AIow 0.1.1 has no what-if window any more.
	private static bool WhatIfOpen(object session) => Maybe(session, "whatIf") is { } window && (bool)Get(Get(window, "State")!, "IsActive")!;

	// AIow cannot work out card and shop values with its newer model format, so they are not forced there.
	private static bool NewModel(object session) => Maybe(session, "loaded") is { } model && Maybe(model, "Nx") is true;

	private static object? Maybe(object target, string name) =>
		target.GetType().GetProperty(name, Any) != null || target.GetType().GetField(name, Any) != null ? Get(target, name) : null;

	// AIow computes the win rate of each option only while its hints are shown and its AI play is off. The log needs them always.
	private static void AllowValues(object __instance, ref bool __result)
	{
		if (__result || off) return;
		bool allow = false;
		Safely(() => allow = !CombatManager.Instance.IsInProgress && !WhatIfOpen(__instance) && !NewModel(__instance)
			&& ((bool)Get(Get(__instance, "play")!, "Active")! || !(bool)Get(Get(__instance, "auto")!, "AiWanted")!));
		__result = allow;
	}

	private static void BeforeMapHints() => inMapHints = true;

	private static void AfterMapHints() => inMapHints = false;

	// Only while the map values are computed: everywhere else the user's own hint setting stands.
	private static void AllowMapValues(object __instance, ref bool __result)
	{
		if (__result || off || !inMapHints) return;
		bool allow = false;
		Safely(() => allow = !WhatIfOpen(__instance));
		__result = allow;
	}

	// With both hints and win rate switched off AIow stops reading the run. Outside combat the log keeps it going.
	private static void StayAwake(ref bool __result)
	{
		if (__result && !off && !CombatManager.Instance.IsInProgress) __result = false;
	}

	// The values stay off the screen when the user has switched the hints off.
	private static bool OnlyWithHints()
	{
		bool show = true;
		Safely(() => show = HintsOn());
		return show;
	}

	// Skipping Execute only postpones the AI's click: AIow asks again on its next poll.
	private static bool WaitForValues(object __instance)
	{
		if (off || !aiLog) return true;
		bool go = true;
		Safely(() =>
		{
			if (CombatManager.Instance.IsInProgress || !(bool)Get(Get(__instance, "play")!, "Active")!) return;
			object? request = Get(__instance, "requested");
			if (request == null) return;
			if (!ReferenceEquals(request, heldRequest))
			{
				heldRequest = request;
				heldSince = Time.GetTicksMsec();
			}
			bool extra = ReferenceEquals(request, seenRequest) && WantsExtra;
			if (Time.GetTicksMsec() - heldSince > (extra ? ExtraHoldMs : HoldMs)) return;
			object drops = Get(__instance, "drops")!;
			bool Busy(object owner) => Get(owner, "pending") is Task { IsCompleted: false };
			go = ReferenceEquals(request, seenRequest) && !Busy(drops) && !Busy(Get(drops, "Map")!) && (!extra || ExtraDone);
		});
		return go;
	}

	private static void BeforeAiAction(object[] __args)
	{
		aiActing = true;
		acting = null;
		aiPurchase = null;
		Safely(() => acting = Ready(__args[1], byAi: true) ? Snapshot(__args[1]) : null);
	}

	private static void AfterAiAction(object[] __args, object? __result)
	{
		aiActing = false;
		Safely(() =>
		{
			if (__result?.ToString() != "Executed" || PurchaseRefused) return;
			// Confirming or skipping without a card is the AI's pick as well.
			if (picking != null) pickedByAi = true;
			Took(acting, __args[1], byAi: true);
		});
		acting = null;
	}

	private static void BeforeClick(NClickableControl __instance, bool ____isPressed)
	{
		if (aiActing || !____isPressed || seenScreen == null) return;
		Safely(() =>
		{
			if (Match(__instance) is { } handle && Ready(handle)) Took(Snapshot(), handle, byAi: false);
		});
	}

	private static string KindOf(object handle) => Get(handle, "Kind")!.ToString()!;

	// The AI also claims rewards, uses potions between fights and plays the crystal sphere. Those are logged for the AI only.
	private static bool Ready(object handle, bool byAi = false) =>
		seenScreen != null && !CombatManager.Instance.IsInProgress && Get(seenSession!, "requested") is { } request && ReferenceEquals(request, seenRequest)
		&& (KindOf(handle) is "PickCardReward" or "CardRewardAlt" or "MapMove" or "EventOption" or "RestOption" or "Buy" or "PickRelic" or "SkipRelic" or "PickBundle" or "SelectCard" or "Leave"
			|| byAi && KindOf(handle) is "TakeReward" or "UsePotion" or "DiscardPotion" or "MinigameCell");

	private static object? Match(NClickableControl clicked)
	{
		if (Get(seenSession!, "requested") is not { } request) return null;
		MethodInfo resolve = seenScreen!.GetType().GetMethod("Resolve", Any)!;
		object? near = null;
		foreach (object handle in (IEnumerable)Get(request, "Handles")!)
		{
			if (KindOf(handle) is "PlayCard" or "EndTurn" or "UsePotion" or "DiscardPotion") continue;
			if (resolve.Invoke(seenScreen, new[] { handle }) is not Control control || !GodotObject.IsInstanceValid(control)) continue;
			if (control == clicked) return handle;
			if (near == null && (control.IsAncestorOf(clicked) || clicked.IsAncestorOf(control))) near = handle;
		}
		return near;
	}

	private static void Took(Choice? choice, object handle, bool byAi)
	{
		if (off) return;
		if (KindOf(handle) == "SelectCard")
		{
			if (CombatManager.Instance.IsInProgress) return;
			// Deck picks can be changed until confirmed, so they are written once the screen has closed.
			if (Get(handle, "A") is CardModel card && !picked.Remove(card)) picked.Add(card);
			pickedByAi = byAi;
			return;
		}
		if (choice == null || picking != null && ReferenceEquals(picking.Root, choice.Root) || ReferenceEquals(seenRequest, loggedRequest)) return;
		int taken = choice.Options.FindIndex(o => Same(o.Handle, handle));
		if (taken < 0) taken = choice.Options.FindIndex(o => KindOf(o.Handle) == KindOf(handle) && Equals(Get(o.Handle, "Slot"), Get(handle, "Slot")));
		if (taken < 0) return;
		loggedRequest = seenRequest;
		Write(choice, new HashSet<int> { taken }, byAi);
	}

	private static bool Same(object a, object b) => KindOf(a) == KindOf(b) && ReferenceEquals(Get(a, "A"), Get(b, "A")) && ReferenceEquals(Get(a, "B"), Get(b, "B"))
		&& ReferenceEquals(Get(a, "Ref"), Get(b, "Ref")) && Equals(Get(a, "Key"), Get(b, "Key"));

	private static Choice? Snapshot(object? act = null)
	{
		if (seenScreen == null || seenRun == null || LocalContext.GetMe(seenRun) is not { } me) return null;
		object context = Get(seenScreen, "Context")!;
		object drops = Get(seenSession!, "drops")!;
		string screen = Get(context, "Screen")!.ToString()!;
		var handles = ((IEnumerable)Get(Get(seenSession!, "requested")!, "Handles")!).Cast<object>().ToList();
		var logits = (float[])Get(seenResult!, "PolicyLogits")!;
		float now = (float)Get(seenResult!, "WinProbCalibrated")!;
		string mode = "";
		var options = new List<Option>();

		Option Make(string name, float? win, float share, bool skip, object handle)
		{
			var card = Get(handle, "A") as CardModel;
			return new Option(Clean(name), win, share, skip, handle, card, card?.CurrentUpgradeLevel ?? 0, card?.Enchantment?.Id);
		}

		if (screen is "CardReward" or "CardSelect" or "Event" or "Shop" && (bool)Get(drops, "Pinned")! && !(bool)Get(drops, "Declined")! && Get(drops, "rows") is IEnumerable ranked)
		{
			mode = Get(drops, "mode")!.ToString()!;
			var names = (string[])Get(drops, "names")!;
			var wins = (float?[])Get(drops, "wins")!;
			int i = 0;
			foreach (object row in ranked)
			{
				object first = ((IEnumerable)Get(row, "Handles")!).Cast<object>().First();
				options.Add(Make(names[i], wins[i], (float)Get(row, "Probability")!, Get(row, "Kind")!.ToString() == "Skip", first));
				i++;
			}
		}
		if (options.Count == 0)
		{
			float[] shares = Softmax(logits);
			float ShareOf(object handle) => handles.IndexOf(handle) is var at && at < shares.Length ? shares[at] : 0f;
			if (screen == "Map")
			{
				var wins = (Dictionary<object, float>)Get(Get(drops, "Map")!, "wins")!;
				foreach (var point in handles.Where(h => KindOf(h) == "MapMove" && Get(h, "A") != null).GroupBy(h => Get(h, "A")!, ReferenceEqualityComparer.Instance))
				{
					string name = OptionName(point.First(), context, screen) + (point.Key is MapPoint place ? $" ({place.coord.col + 1}번째 칸)" : "");
					options.Add(Make(name, wins.TryGetValue(point.Key!, out float win) ? win : null, point.Sum(ShareOf), false, point.First()));
				}
			}
			else
			{
				foreach (object handle in handles.Where(h => act != null && KindOf(h) == "TakeReward" || KindOf(h) is not ("UsePotion" or "DiscardPotion" or "TakeReward")))
					options.Add(Make(OptionName(handle, context, screen), ExtraWin(handle), ShareOf(handle), false, handle));
			}
		}
		// A potion used between fights is not in the lists above.
		if (act != null && KindOf(act) is "UsePotion" or "DiscardPotion")
			options.Add(Make((KindOf(act!) == "UsePotion" ? "포션 사용: " : "") + OptionName(act!, context, screen), null, 0f, false, act!));
		// The crystal sphere offers every cell with every tool: only the likeliest few are kept next to the one taken.
		if (screen == "CrystalSphere" && act != null)
			options = options.OrderByDescending(o => Same(o.Handle, act)).ThenByDescending(o => o.Share).Take(5).ToList();
		// A rest with a single possible action and a shop with nothing affordable are still visits, so the AI's are kept.
		int least = act != null && (screen == "Shop" || screen == "Rest" && KindOf(act) == "RestOption") ? 1 : 2;
		if (options.Count < least) return null;
		string kind = screen switch
		{
			"CardReward" => "카드 보상",
			"Map" => "지도",
			"Shop" => "상점",
			"Event" => "이벤트",
			"Rest" => "휴식",
			"Treasure" => "유물 상자",
			"Rewards" => "보상",
			"Bundle" => "카드 묶음",
			"CrystalSphere" => "수정구",
			"CardSelect" => mode switch { "Removal" => "카드 제거", "Transform" => "카드 변화", "Upgrade" => "카드 강화", "Duplicate" => "카드 복제", "Enchant" => "인챈트", _ => "카드 선택" },
			_ => "기타"
		};
		return new Choice(Get(seenScreen, "Root")!, kind, now, options, seenRun.Rng.StringSeed, me.Character.Id.Entry, seenRun.TotalFloor,
			me.Creature.CurrentHp, me.Creature.MaxHp, me.Gold, me.Deck.Cards.Count(), me.Relics.Count(), seenRun.AscensionLevel, mode, PlaceName(seenRun), seenRun.Acts[0].Id.Entry, HeldBy(me));
	}

	private static string OptionName(object handle, object context, string screen)
	{
		Type text = AiowType("Sts2AiMod.ChoiceText");
		if (screen == "Rest" && KindOf(handle) == "RestOption") return (string)text.GetMethod("RestName", Any)!.Invoke(null, new object?[] { handle, context, true, null })!;
		return (string)text.GetMethod("Of", Any)!.Invoke(null, new[] { handle, context, true })!;
	}

	private static float[] Softmax(float[] logits)
	{
		double top = logits.Where(float.IsFinite).DefaultIfEmpty(0f).Max();
		double[] e = logits.Select(l => float.IsFinite(l) ? Math.Exp(l - top) : 0.0).ToArray();
		double sum = e.Sum();
		return e.Select(x => (float)(x / sum)).ToArray();
	}

	private static void FinishPick()
	{
		Choice? choice = picking;
		var clicked = new HashSet<CardModel>(picked);
		picking = null;
		picked.Clear();
		pickGoneAt = 0;
		if (choice == null || seenRun == null || LocalContext.GetMe(seenRun) is not { } me) return;
		var deck = new HashSet<CardModel>(me.Deck.Cards);
		// What really happened to the deck beats the clicks: a click can be undone in the confirm window.
		bool Taken(Option o) => o.Card != null && choice.Mode switch
		{
			"Removal" or "Transform" => !deck.Contains(o.Card),
			"Upgrade" => o.Card.CurrentUpgradeLevel > o.Level,
			"Enchant" => !Equals(o.Card.Enchantment?.Id, o.Enchantment),
			_ => clicked.Contains(o.Card)
		};
		var taken = Enumerable.Range(0, choice.Options.Count).Where(i => Taken(choice.Options[i])).ToHashSet();
		if (taken.Count == 0) taken = Enumerable.Range(0, choice.Options.Count).Where(i => choice.Options[i].Skip).ToHashSet();
		if (taken.Count > 0) Write(choice, taken, pickedByAi);
	}

	private static void LogTick()
	{
		Hook();
		if (off) return;
		Safely(ExtraTick);
		ulong time = Time.GetTicksMsec();
		Safely(() => AutoRunTick(time));
		if (time < nextLogCheck) return;
		nextLogCheck = time + 250;
		Safely(() => FightTick(time));
		if (!toldShared && Shared && RunManager.Instance is { IsInProgress: true })
		{
			toldShared = true;
			Say("선택 기록이 모드 제작자의 시트로 전송돼요. (끄기: Ctrl+Alt+F8)", 12);
		}
		if (picking != null)
		{
			bool open = picking.Root is Node node && GodotObject.IsInstanceValid(node) && node.IsInsideTree() && (node is not CanvasItem item || item.IsVisibleInTree());
			if (open) pickGoneAt = 0;
			else if (pickGoneAt == 0) pickGoneAt = time;
			else if (time - pickGoneAt > SettleMs) Safely(FinishPick);
		}
		Safely(() => CheckResults(time));
		if (sending != null || BatchDue(time)) return;
		if (ended.TryDequeue(out string? over))
		{
			SendLog(silent: RunManager.Instance is { IsInProgress: true }, over);
			return;
		}
		if (unsentSeed == null) return;
		// Each finished floor is sent without a message, so a crash loses little. The same run always fills the same tab.
		bool running = RunManager.Instance is { IsInProgress: true };
		if (!running || seenRun != null && seenRun.TotalFloor > unsentFloor && picking == null) SendLog(silent: running);
	}
}
