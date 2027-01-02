using System;
using System.Collections;
using System.Collections.Generic;
using System.Linq;
using System.Reflection;
using System.Threading.Tasks;
using Godot;
using HarmonyLib;
using MegaCrit.Sts2.Core.Combat;
using MegaCrit.Sts2.Core.Context;
using MegaCrit.Sts2.Core.Entities.Merchant;
using MegaCrit.Sts2.Core.Entities.Players;
using MegaCrit.Sts2.Core.Entities.RestSite;
using MegaCrit.Sts2.Core.Models;
using MegaCrit.Sts2.Core.Models.Relics;
using MegaCrit.Sts2.Core.Runs;

namespace CardScorer;

// AIow gives no win rates at rest sites, and none for a whole shop when the option it likes best is one it cannot work out (mostly card
// removal). Its model can judge any "what if" state, so this builds the missing states and asks the same model:
// removal and smithing count as their best card, and rest options are judged as they stand on the map after the rest.
public static partial class Entry
{
	private const ulong ExtraHoldMs = 6000;

	private static object? extraRequest;
	private static bool extraStarted;
	private static Task? extraTask;
	private static List<object> extraOwners = new();
	private static readonly Dictionary<object, float> extraWins = new(ReferenceEqualityComparer.Instance);
	private static object? extraContent;

	private static void AddWins(Harmony harmony, Func<string, HarmonyMethod> mine) =>
		harmony.Patch(AiowType("Sts2AiMod.PolicyRows").GetMethod("For", Any)!, postfix: mine(nameof(AfterPolicyRows)));

	private static bool WantsExtra => seenScreen != null && Get(Get(seenScreen, "Context")!, "Screen")!.ToString() is "Rest" or "Shop";

	private static bool ExtraDone => ReferenceEquals(extraRequest, seenRequest) && extraStarted && extraTask == null;

	private static float? ExtraWin(object handle) =>
		ReferenceEquals(extraRequest, seenRequest) && extraWins.TryGetValue(handle, out float win) ? win : null;

	private static void ExtraTick()
	{
		if (seenScreen == null || seenSession == null || seenRequest == null || CombatManager.Instance.IsInProgress) return;
		if (!ReferenceEquals(Get(seenSession, "requested"), seenRequest)) return;
		if (!ReferenceEquals(extraRequest, seenRequest))
		{
			extraRequest = seenRequest;
			extraStarted = false;
			extraTask = null;
			extraContent = null;
			extraWins.Clear();
		}
		if (!extraStarted)
		{
			if (!WantsExtra) return;
			// AIow's own values run in the same queue, and a new request there would cancel them.
			object drops = Get(seenSession, "drops")!;
			if (Get(drops, "pending") is Task) return;
			extraStarted = true;
			if (off || NewModel(seenSession) || !(bool)Get(seenSession, "CardDropsAllowed")!) return;
			StartExtra(drops);
			return;
		}
		if (extraTask is not { IsCompleted: true } done) return;
		extraTask = null;
		if (!done.IsCompletedSuccessfully)
		{
			if (done.IsFaulted) GD.PushWarning("CardScorer: no extra win rates: " + done.Exception!.GetBaseException().Message);
			return;
		}
		var results = (Array)Get(done, "Result")!;
		for (int i = 0; i < extraOwners.Count && i < results.Length; i++)
		{
			float win = (float)Get(results.GetValue(i)!, "WinProbCalibrated")!;
			if (float.IsFinite(win) && (!extraWins.TryGetValue(extraOwners[i], out float best) || win > best)) extraWins[extraOwners[i]] = win;
		}
		ShowExtra(Get(seenSession, "drops")!);
	}

	private static bool Judged(object drops) => (bool)Get(drops, "Pinned")! && !(bool)Get(drops, "Declined")! && Get(drops, "rows") is ICollection { Count: > 0 };

	private static void StartExtra(object drops)
	{
		object context = Get(seenScreen!, "Context")!;
		bool rest = Get(context, "Screen")!.ToString() == "Rest";
		if (seenRun == null || LocalContext.GetMe(seenRun) is not { } me) return;
		var open = new List<object>();
		if (!rest && Judged(drops))
		{
			// AIow worked out this shop. Only the options it left out are missing.
			var wins = (float?[])Get(drops, "wins")!;
			int at = 0;
			foreach (object row in (IEnumerable)Get(drops, "rows")!)
				if (wins[at++] == null) open.Add(((IEnumerable)Get(row, "Handles")!).Cast<object>().First());
		}
		else open.AddRange(((IEnumerable)Get(seenRequest!, "Handles")!).Cast<object>());

		var owners = new List<object>();
		Type live = AiowType("Sts2LiveFrame.LiveContext");
		object at0 = context;
		if (rest)
		{
			at0 = Activator.CreateInstance(live, nonPublic: true)!;
			PropertyInfo screen = live.GetProperty("Screen", Any)!;
			screen.SetValue(at0, Enum.Parse(screen.PropertyType, "Map"));
		}
		object model = Get(seenSession!, "loaded")!;
		MethodInfo capture = AiowType("Sts2LiveFrame.FrameKit").GetMethods(Any).Single(m => m.Name == "Capture" && m.GetParameters().Length == 4);
		var frames = new List<byte[]>();
		bool macro = true;
		foreach (object handle in open)
		{
			if (!rest && KindOf(handle) == "Leave")
			{
				extraWins[handle] = (float)Get(seenResult!, "WinProbCalibrated")!;
				continue;
			}
			foreach (object state in rest ? RestStates(handle, me) : ShopStates(handle, me))
			{
				object? frame = capture.Invoke(null, new[] { at0, Get(model, "Format"), Get(model, "Tactical"), state });
				if (frame == null || Get(frame, "Auto") != null || Get(frame, "Handles") is not Array { Length: > 0 }) continue;
				macro = (bool)Get(frame, "IsMacro")!;
				frames.Add((byte[])Get(frame, "Bytes")!);
				owners.Add(handle);
			}
		}
		extraOwners = owners;
		if (frames.Count == 0)
		{
			ShowExtra(drops);
			return;
		}
		object worker = Get(seenSession!, "worker")!;
		extraTask = (Task)worker.GetType().GetMethod("InferDrops", Any)!.Invoke(worker, new object[] { Get(model, "Character")!, frames, seenRun.TotalFloor, RunManager.Instance.IsDread(), macro })!;
	}

	private static object State(params (string Name, object? Value)[] changes)
	{
		Type type = AiowType("Sts2Headless.WhatIfState");
		object state = type.GetMethod("<Clone>$", Any)!.Invoke(type.GetField("None", Any)!.GetValue(null), null)!;
		foreach ((string name, object? value) in changes) type.GetProperty(name, Any)!.SetValue(state, value);
		return state;
	}

	private static IEnumerable<CardModel> Distinct(IEnumerable<CardModel> cards) =>
		cards.GroupBy(c => (c.Id, c.CurrentUpgradeLevel, c.Enchantment?.Id)).Select(g => g.First());

	// Digging, cooking and the like give something random or more than one thing at once, so they stay without a value.
	private static IEnumerable<object> RestStates(object handle, Player me)
	{
		if (KindOf(handle) != "RestOption") yield break;
		object? option = Get(handle, "A") as RestSiteOption ?? Get(handle, "Ref") as RestSiteOption;
		if (option is HealRestSiteOption)
		{
			object info = AiowType("Sts2Headless.DecisionRules").GetMethod("RestHealInfo", Any)!.Invoke(null, new object[] { me })!;
			yield return State(("DeltaHp", Get(info, "Item1")));
		}
		else if (option is SmithRestSiteOption)
		{
			MethodInfo upgraded = AiowType("Sts2AiMod.WhatIfCards").GetMethod("Upgraded", Any)!;
			foreach (CardModel card in Distinct(me.Deck.Cards.Where(c => c.IsUpgradable)))
				if (upgraded.Invoke(null, new object[] { card }) is { } better) yield return State(("RemovedDeckCard", card), ("AddedDeckCard", better), ("UpgradeInPlace", true));
		}
	}

	private static IEnumerable<object> ShopStates(object handle, Player me)
	{
		if (KindOf(handle) != "Buy") yield break;
		if (Get(handle, "Ref") is not MerchantCardRemovalEntry removal)
		{
			if (AiowType("Sts2AiMod.ChoiceEffects").GetMethod("Of", Any)!.Invoke(null, new[] { handle, null, me }) is { } known && (bool)Get(known, "IsActive")!) yield return known;
			yield break;
		}
		// The same relics that keep AIow from judging any purchase.
		if (!removal.IsStocked || me.Relics.Any(r => r is TheCourier { IsMelted: false } or MawBank { IsMelted: false, IsUsedUp: false })) yield break;
		foreach (CardModel card in Distinct(me.Deck.Cards.Where(c => c.IsRemovable)))
			yield return State(("DeltaGold", -removal.Cost), ("SoldEntry", removal), ("RemovedDeckCard", card));
	}

	private static void ShowExtra(object drops)
	{
		if (extraWins.Count == 0) return;
		object context = Get(seenScreen!, "Context")!;
		string screen = Get(context, "Screen")!.ToString()!;
		if (screen == "Shop" && Judged(drops))
		{
			var wins = (float?[])Get(drops, "wins")!;
			int i = 0;
			foreach (object row in (IEnumerable)Get(drops, "rows")!)
			{
				if (i < wins.Length && wins[i] == null) wins[i] = ExtraWin(((IEnumerable)Get(row, "Handles")!).Cast<object>().First());
				i++;
			}
			drops.GetType().GetMethod("Publish", Any)!.Invoke(drops, null);
			return;
		}
		if (Snapshot() is not { } choice) return;
		Type text = AiowType("Sts2AiMod.UiText");
		var rows = choice.Options.OrderByDescending(o => o.Share).Take(6).Select(o => (o.Name, o.Share, o.Win, true)).ToList();
		object lines = text.GetMethod("RewardLines", Any)!.Invoke(null, new object?[] { rows, false, Korean, "기준" })!;
		object mode = Enum.Parse(AiowType("Sts2AiMod.PolicyScreen"), screen);
		object title = text.GetMethod("PickTitle", Any)!.Invoke(null, new[] { mode, Korean })!;
		extraContent = text.GetMethod("DeltaPanel", Any)!.Invoke(null, new[] { title, lines, Korean });
	}

	// AIow shows only its preferences on these screens. The same panel with win rates takes their place.
	private static void AfterPolicyRows(object __0, ref object? __result)
	{
		if (off || extraContent == null || __result == null || !ReferenceEquals(__0, extraRequest)) return;
		__result = extraContent;
	}
}
