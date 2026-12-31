using System;
using System.Linq;
using System.Reflection;
using Godot;
using HarmonyLib;
using MegaCrit.Sts2.Core.Nodes.GodotExtensions;

namespace CardScorer;

// Every place where the mod hooks into AIow and the game. It runs once AIow is loaded.
public static partial class Entry
{
	private static bool hooked;

	private static void Hook()
	{
		if (hooked) return;
		aiow ??= AppDomain.CurrentDomain.GetAssemblies().FirstOrDefault(a => a.GetName().Name == "AIow");
		if (aiow == null) return;
		hooked = true;
		var harmony = new Harmony("CardScorer.ChoiceLog");
		HarmonyMethod Mine(string name) => new(typeof(Entry).GetMethod(name, Any)!);
		Type session = AiowType("Sts2AiMod.ModEntry+Session");
		harmony.Patch(session.GetMethod("RankedPanel", Any)!, postfix: Mine(nameof(AfterPanel)));
		harmony.Patch(session.GetProperty("CardDropsAllowed", Any)!.GetGetMethod(true)!, postfix: Mine(nameof(AllowValues)));
		harmony.Patch(session.GetProperty("MapBadgesAllowed", Any)!.GetGetMethod(true)!, postfix: Mine(nameof(AllowMapValues)));
		harmony.Patch(session.GetMethod("MapHints", Any)!, prefix: Mine(nameof(BeforeMapHints)), finalizer: Mine(nameof(AfterMapHints)));
		harmony.Patch(session.GetMethod("Idle", Any)!, postfix: Mine(nameof(StayAwake)));
		Type overlay = AiowType("Sts2AiMod.HighlightOverlay");
		foreach (string show in new[] { "ShowDrops", "UpdateDrops", "ShowMapBadges" }) harmony.Patch(overlay.GetMethod(show, Any)!, prefix: Mine(nameof(OnlyWithHints)));
		harmony.Patch(session.GetMethod("Execute", Any)!, prefix: Mine(nameof(WaitForValues)));
		harmony.Patch(AiowType("Sts2AiMod.HandleExec").GetMethod("Execute", Any)!, prefix: Mine(nameof(BeforeAiAction)), finalizer: Mine(nameof(AfterAiAction)));
		harmony.Patch(session.GetMethod("Tick", Any)!, prefix: Mine(nameof(BeforeSessionTick)));
		harmony.Patch(typeof(MegaCrit.Sts2.Core.Nodes.Screens.GameOverScreen.NGameOverScreen).GetMethod("_Ready", Any)!, postfix: Mine(nameof(AfterGameOver)));
		harmony.Patch(typeof(NClickableControl).GetMethod("OnReleaseHandler", Any)!, prefix: Mine(nameof(BeforeClick)));
		Safely(() => GuardRooms(harmony, Mine));
		Safely(() => GuardGrids(harmony, Mine));
		Safely(() => GuardShops(harmony, Mine));
		Safely(() => AddWins(harmony, Mine));
		Safely(() => GuardAiPlay(harmony, Mine));
		Safely(() => WatchFights(harmony, Mine));
		Safely(() => GuardMonsters(harmony, Mine));
		Safely(() => harmony.Patch(typeof(MegaCrit.Sts2.Core.Saves.SaveManager).GetMethod("SavePrefsFile", Any)!, prefix: Mine(nameof(BeforePrefsSaved)), postfix: Mine(nameof(AfterPrefsSaved))));
		GD.Print("CardScorer: choice log ready");
	}

	// A fault in the log must never reach AIow or the game.
	private static void Safely(Action action)
	{
		try { action(); }
		catch (Exception e) { GD.PushWarning("CardScorer log: " + (e is TargetInvocationException { InnerException: { } inner } ? inner : e)); }
	}
}
