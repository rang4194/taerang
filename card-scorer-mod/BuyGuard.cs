using System.Collections.Generic;
using System.Linq;
using System.Threading.Tasks;
using Godot;
using HarmonyLib;
using MegaCrit.Sts2.Core.Entities.Merchant;
using MegaCrit.Sts2.Core.Entities.Players;
using MegaCrit.Sts2.Core.Models.Events;
using MegaCrit.Sts2.Core.Multiplayer.Game;

namespace CardScorer;

// AIow counts only gold and free potion slots, so with Sozu it keeps buying a potion the game refuses, and its AI play switches itself off
// after three tries. Its shop rules already take a list of entries that cannot be bought, but AIow leaves that list empty. This fills it.
public static partial class Entry
{
	private static readonly HashSet<object> refused = new(ReferenceEqualityComparer.Instance);
	private static Task<bool>? aiPurchase;

	private static void GuardShops(Harmony harmony, System.Func<string, HarmonyMethod> mine)
	{
		System.Type rules = AiowType("Sts2Headless.DecisionRules");
		harmony.Patch(rules.GetMethod("Shop", Any)!, prefix: mine(nameof(BeforeShop)));
		harmony.Patch(rules.GetMethod("FakeMerchantShop", Any)!, prefix: mine(nameof(BeforeFakeShop)));
		harmony.Patch(typeof(MerchantSynchronizer).GetMethod("PurchaseLocalEntry", Any)!, postfix: mine(nameof(AfterPurchase)));
	}

	private static void BeforeShop(MerchantInventory inv, Player me, ref IReadOnlySet<object>? failed) => failed = Unbuyable(inv, me, failed);

	private static void BeforeFakeShop(FakeMerchant fm, Player me, ref IReadOnlySet<object>? failed) => failed = Unbuyable(fm.Inventory, me, failed);

	private static IReadOnlySet<object>? Unbuyable(MerchantInventory? shop, Player me, IReadOnlySet<object>? failed)
	{
		if (off || shop == null) return failed;
		IReadOnlySet<object>? all = failed;
		Safely(() =>
		{
			var set = new HashSet<object>(failed ?? Enumerable.Empty<object>(), ReferenceEqualityComparer.Instance);
			foreach (MerchantEntry entry in shop.AllEntries)
				if (refused.Contains(entry) || entry is MerchantPotionEntry { Model: { } potion } && !MegaCrit.Sts2.Core.Hooks.Hook.ShouldProcurePotion(me.RunState, me.Creature.CombatState, potion, me)) set.Add(entry);
			all = set;
		});
		return all;
	}

	// Whatever else the game refuses, or the AI cancels, is not tried again in the same shop.
	private static void AfterPurchase(MerchantEntry entry, Task<bool> __result)
	{
		if (off || !aiActing) return;
		aiPurchase = __result;
		__result.ContinueWith(t =>
		{
			if (t.IsCompletedSuccessfully && t.Result) return;
			refused.Add(entry);
			GD.Print("CardScorer: the AI will not try this shop entry again");
		}, TaskContinuationOptions.ExecuteSynchronously);
	}

	private static bool PurchaseRefused => aiPurchase is { IsCompleted: true } done && !(done.IsCompletedSuccessfully && done.Result);
}
