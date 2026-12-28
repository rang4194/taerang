using System.Collections;
using Godot;
using HarmonyLib;
using MegaCrit.Sts2.Core.Multiplayer.Game;
using MegaCrit.Sts2.Core.Runs;

namespace CardScorer;

// AIow takes a chest that has not finished appearing for one that is already open and walks on without the relic.
// The game then still waits for that relic to be picked and the next treasure room fails to load, which stops the run.
public static partial class Entry
{
	private const ulong ChestWaitMs = 15_000;
	private static ulong chestSince;

	private static void GuardChests(Harmony harmony, System.Func<string, HarmonyMethod> mine)
	{
		harmony.Patch(AiowType("Sts2AiMod.LiveEncoderBridge").GetMethod("Read", Any)!, postfix: mine(nameof(WaitForChest)));
		harmony.Patch(typeof(TreasureRoomRelicSynchronizer).GetMethod("BeginRelicPicking", Any)!, prefix: mine(nameof(EndOldPicking)));
	}

	// No screen means "not ready yet" to AIow: it looks again on its next poll and opens the chest once it can be clicked.
	private static void WaitForChest(ref object? __result)
	{
		if (off || __result == null) return;
		bool wait = false;
		object screen = __result;
		Safely(() =>
		{
			object context = Get(screen, "Context")!;
			bool early = Get(context, "Screen")!.ToString() == "Treasure" && (bool)Get(context, "ChestOpened")!
				&& Get(context, "Relics") is not ICollection { Count: > 0 }
				&& RunManager.Instance?.TreasureRoomRelicSynchronizer?.CurrentRelics is { Count: > 0 };
			ulong now = Time.GetTicksMsec();
			if (!early) chestSince = 0;
			else if (chestSince == 0) chestSince = now;
			wait = early && now - chestSince < ChestWaitMs;
		});
		if (wait) __result = null;
	}

	// Without this the game throws here. Only for a single player: in multiplayer the picking belongs to everyone.
	private static void EndOldPicking(TreasureRoomRelicSynchronizer __instance, IRunState ____runState) => Safely(() =>
	{
		if (off || __instance.CurrentRelics == null || ____runState.Players.Count != 1) return;
		typeof(TreasureRoomRelicSynchronizer).GetMethod("EndRelicVoting", Any)!.Invoke(__instance, null);
		GD.Print("CardScorer: closed the relic picking left over from the last treasure room");
	});
}
