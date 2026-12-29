import unittest
from unittest.mock import patch

from dynasty_dashboard import contract_agent as agent

IDS = "gsis_id,sleeper_id\n00-1,10\n00-2,11\n00-3,12\n00-3,13\n"
DEALS = ("gsis_id,is_active,year_signed,years,value,otc_id\n"
         "00-1,FALSE,2019,4,30,7\n00-1,TRUE,2023,5,275,7\n"
         "00-2,FALSE,2023,4,150,8\n00-3,TRUE,2023,4,200,9\n")


class ContractTests(unittest.TestCase):
    def test_only_unique_active_matches_and_no_inferred_expiration(self):
        data = agent.index_contracts(IDS, DEALS)
        self.assertEqual(list(data), ["10"])
        self.assertEqual(data["10"]["contract_span"], "5 years signed in 2023 for $275M")
        self.assertNotIn("final_year", data["10"])

    def test_empty_join_is_failure(self):
        with self.assertRaises(ValueError):
            agent.index_contracts(IDS, DEALS.replace("TRUE", "FALSE"))

    @patch.object(agent, "load_player_cache", return_value={"10": {"full_name": "Player"}})
    @patch.object(agent, "save_player_cache")
    @patch.object(agent, "fetch_contracts")
    def test_one_download_caches_hits_and_misses(self, fetch, save, load):
        fetch.return_value = agent.index_contracts(IDS, DEALS)
        roster = [{"player_id": "10"}, {"player_id": "11"}]
        first = agent.run(roster)
        self.assertTrue(first["10"]["found"])
        self.assertFalse(first["11"]["found"])
        self.assertEqual(agent.run(roster), first)
        self.assertEqual(load.return_value["10"]["full_name"], "Player")
        fetch.assert_called_once()
        save.assert_called_once()

    @patch.object(agent, "load_player_cache", return_value={"10": {"contract": {"found": True}}})
    @patch.object(agent, "save_player_cache")
    @patch.object(agent, "fetch_contracts", side_effect=ValueError("offline"))
    def test_outage_preserves_previous_cache(self, fetch, save, load):
        with self.assertRaises(ValueError):
            agent.run([{"player_id": "10"}])
        save.assert_not_called()
