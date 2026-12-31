using System;
using System.Collections.Generic;
using System.Linq;
using System.Reflection;
using Godot;
using HarmonyLib;
using MegaCrit.Sts2.Core.Combat;
using MegaCrit.Sts2.Core.Combat.History.Entries;
using MegaCrit.Sts2.Core.Context;
using MegaCrit.Sts2.Core.Runs;

namespace CardScorer;

// Fight summary: one line for every fight AIow's AI play finishes, in the same file as its other choices (AiLog.cs).
// The game keeps a history of the fight itself but clears it when the fight ends, so it is read just before that.
public static partial class Entry
{
	private const string FightKind = "전투";
	// The AI play can let go a moment before the fight is over, or switch itself off and come back (Revive.cs).
	private const ulong AiFightMs = 5000;

	private static ulong aiFoughtAt;
	private static object? loggedFight;

	private static void WatchFights(Harmony harmony, Func<string, HarmonyMethod> mine)
	{
		foreach (var (end, watcher) in new[] { ("EndCombatInternal", nameof(BeforeFightWon)), ("ProcessPendingLoss", nameof(BeforeFightLost)) })
		{
			MethodInfo[] found = typeof(CombatManager).GetMethods(Any).Where(m => m.Name == end).ToArray();
			if (found.Length == 0) GD.PushWarning($"CardScorer: {end} not found, those fights are not logged");
			foreach (MethodInfo method in found) harmony.Patch(method, prefix: mine(watcher));
		}
	}

	private static void FightTick(ulong time)
	{
		if (CombatManager.Instance.IsInProgress && AiWanted) aiFoughtAt = time;
	}

	private static void BeforeFightWon() => Safely(() => LogFight(lost: false));

	private static void BeforeFightLost() => Safely(() => LogFight(lost: true));

	private static void LogFight(bool lost)
	{
		if (off || !aiLog || aiFoughtAt == 0 || Time.GetTicksMsec() - aiFoughtAt > AiFightMs) return;
		if (CombatManager.Instance.DebugOnlyGetState() is not { } fight || ReferenceEquals(fight, loggedFight)) return;
		if (RunManager.Instance.DebugOnlyGetState() is not RunState run || LocalContext.GetMe(run) is not { } me) return;
		// The game may look for a loss that is not there.
		if (lost && me.Creature.CurrentHp > 0) return;
		loggedFight = fight;

		var history = CombatManager.Instance.History.Entries.ToList();
		int hpLost = history.OfType<DamageReceivedEntry>().Where(e => ReferenceEquals(e.Receiver, me.Creature)).Sum(e => Math.Max(0, e.Result.UnblockedDamage));
		var potions = history.OfType<PotionUsedEntry>().Where(e => ReferenceEquals(e.Actor, me.Creature)).Select(e => Clean(e.Potion.Title.GetFormattedText()));
		// Counted when a play starts, as the card that ends the fight may never count as finished. A card played twice by an effect counts once.
		var cards = history.OfType<CardPlayStartedEntry>().Where(e => ReferenceEquals(e.CardPlay.Player, me) && e.CardPlay.IsFirstInSeries).Select(e => Clean(e.CardPlay.Card.Title));
		int turns = me.PlayerCombatState?.TurnNumber ?? fight.RoundNumber;
		string enemy = fight.Encounter == null ? "" : Clean(fight.Encounter.Title.GetFormattedText());

		string seed = run.Rng.StringSeed;
		string path = AiPath(seed);
		StartLog(path, byAi: true, seed, me.Character.Id.Entry, run.AscensionLevel, run.Acts[0].Id.Entry);
		// The empty ones are the values only a choice has: base, win, share and effect.
		AppendLog(path, new[]
		{
			string.Join("\t", NextNumber(path), run.TotalFloor, FightKind, enemy, "", "", "1", "", "AI", me.Creature.CurrentHp, me.Creature.MaxHp, me.Gold, me.Deck.Cards.Count(), me.Relics.Count(),
				fight.Encounter?.Id.Entry ?? "", "", PlaceName(run), turns, hpLost, Tally(potions), Tally(cards))
		});
		AddToBatch(seed);
	}

	// "수비 x3 / 강타 x2", the most used first.
	private static string Tally(IEnumerable<string> names) =>
		string.Join(" / ", names.GroupBy(n => n).OrderByDescending(g => g.Count()).Select(g => $"{g.Key} x{g.Count()}"));
}
