from pipstream.cli import public_keys
from pipstream.common.vault import generate_keypair


def test_public_keys_are_read_back_from_the_private_ones():
    (a, a_pub), (b, b_pub) = generate_keypair(), generate_keypair()
    assert public_keys({"PS_INTAKE_PRIVATE_KEY": a, "PS_EXECUTOR_PRIVATE_KEY": b}) == \
        f"PS_INTAKE_PUBLIC_KEY={a_pub}\nPS_EXECUTOR_PUBLIC_KEY={b_pub}\n"
