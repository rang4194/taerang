using Godot;
using HarmonyLib;
using MegaCrit.Sts2.Core.Nodes.Cards;
using MegaCrit.Sts2.Core.Nodes.Screens.CardSelection;

namespace CardScorer;

// A card selection screen only creates the rows near the visible part of the list. If AIow's AI wants a card further down, it finds
// nothing to click, and after three failed clicks it switches itself off. With every row created, it can click any card.
public static partial class Entry
{
	private static void GuardGrids(Harmony harmony, System.Func<string, HarmonyMethod> mine) =>
		harmony.Patch(typeof(NCardGrid).GetMethod("CalculateRowsNeeded", Any)!, postfix: mine(nameof(AllRows)));

	private static void AllRows(NCardGrid __instance, ref int __result)
	{
		if (off) return;
		int rows = __result;
		Safely(() =>
		{
			for (Node? node = __instance.GetParent(); node != null; node = node.GetParent())
			{
				if (node is not NCardGridSelectionScreen) continue;
				int all = (int)typeof(NCardGrid).GetMethod("GetTotalRowCount", Any)!.Invoke(__instance, null)!;
				if (all > rows) GD.Print($"CardScorer: created all {all} rows of a card selection instead of {rows}");
				rows = System.Math.Max(rows, all);
				return;
			}
		});
		__result = rows;
	}
}
