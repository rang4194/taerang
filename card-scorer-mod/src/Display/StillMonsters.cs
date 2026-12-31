using System;
using System.Collections.Generic;
using System.Linq;
using Godot;
using HarmonyLib;
using MegaCrit.Sts2.Core.Bindings.MegaSpine;
using MegaCrit.Sts2.Core.Nodes.Combat;
using MegaCrit.Sts2.Core.Nodes.Rooms;

namespace CardScorer;

// Still monsters (Ctrl+Alt+F3, off at start): enemies stay visible but do not move. Attacks, hits and other one-time animations
// are rushed through within a frame or two, so the monster still ends up in the right pose, and a pose that repeats is stopped.
// The game waits by its own clock and never for these animations, so the fight goes on as usual. Only a dying monster moves normally.
public static partial class Entry
{
	private const float Rush = 100f;
	// The blend from the last animation into the resting pose has to finish before it is stopped.
	private const int BlendFrames = 3;

	private static readonly Dictionary<ulong, (NCreature Node, float Speed, int Resting)> stilled = new();
	private static bool stillWanted, stillKeyWasDown;

	private static void GuardMonsters(Harmony harmony, Func<string, HarmonyMethod> mine) =>
		harmony.Patch(typeof(NCreature).GetMethod("AnimShake", Any)!, prefix: mine(nameof(BeforeShake)));

	private static bool BeforeShake(NCreature __instance) => !stillWanted || off || !__instance.Entity.IsEnemy;

	private static void StillTick()
	{
		bool down = Input.IsKeyPressed(Key.F3) && Input.IsKeyPressed(Key.Ctrl) && Input.IsKeyPressed(Key.Alt) && !Input.IsKeyPressed(Key.Shift);
		if (down && !stillKeyWasDown && !off)
		{
			stillWanted = !stillWanted;
			Say(stillWanted ? "몬스터 움직임 꺼짐 (Ctrl+Alt+F3: 다시 켜기)" : "몬스터 움직임 켜짐", 5);
		}
		stillKeyWasDown = down;

		if (!stillWanted || off)
		{
			foreach (var (node, _, _) in stilled.Values)
				if (GodotObject.IsInstanceValid(node)) node.SpineAnimation.SetTimeScale(1f);
			stilled.Clear();
			return;
		}
		if (NCombatRoom.Instance is not { } room || !GodotObject.IsInstanceValid(room))
		{
			stilled.Clear();
			return;
		}
		foreach (NCreature node in room.CreatureNodes.Concat(room.RemovingCreatureNodes))
			if (GodotObject.IsInstanceValid(node) && node.Entity.IsEnemy && node.HasSpineAnimation) Still(node);
	}

	private static void Still(NCreature node)
	{
		using MegaTrackEntry? track = node.SpineAnimation.GetCurrentTrack();
		if (track == null) return;
		ulong id = node.GetInstanceId();
		var (_, speed, resting) = stilled.GetValueOrDefault(id, (node, 1f, 0));
		bool rests = track.IsLoop() || track.IsComplete();
		resting = rests ? resting + 1 : 0;
		float wanted = rests && resting > BlendFrames ? 0f : node.Entity.IsDead ? 1f : Rush;
		if (wanted != speed) node.SpineAnimation.SetTimeScale(wanted);
		stilled[id] = (node, wanted, resting);
	}
}
